#include "core/user_settings.h"
#include "core/util.h"

#include <bcrypt.h>
#include <limits>

#pragma comment(lib, "bcrypt.lib")

namespace
{
class DeviceSettingsLock
{
public:
    DeviceSettingsLock()
    {
        m_handle = CreateMutexW(nullptr, FALSE, L"Local\\ERC.Tools.DeviceSettings");
        if (m_handle) {
            const DWORD result = WaitForSingleObject(m_handle, 1500);
            m_locked = result == WAIT_OBJECT_0 || result == WAIT_ABANDONED;
        }
    }

    ~DeviceSettingsLock()
    {
        if (m_locked)
            ReleaseMutex(m_handle);
        if (m_handle)
            CloseHandle(m_handle);
    }

    explicit operator bool() const { return m_locked; }

    DeviceSettingsLock(const DeviceSettingsLock&) = delete;
    DeviceSettingsLock& operator=(const DeviceSettingsLock&) = delete;

private:
    HANDLE m_handle = nullptr;
    bool m_locked = false;
};

json ReadDocument(const std::filesystem::path& path)
{
    std::ifstream in(path, std::ios::binary);
    if (in) {
        auto document = json::parse(in, nullptr, false);
        if (document.is_object())
            return document;
    }
    return json::object();
}

bool WriteDocument(const std::filesystem::path& path, const json& document)
{
    if (path.empty())
        return false;

    const std::string bytes = document.dump();
    const auto folder = path.parent_path();
    std::error_code error;
    std::filesystem::create_directories(folder, error);
    if (error)
        return false;

    // Write beside the destination and replace it only after a complete write.
    GUID id{};
    wchar_t suffix[40]{};
    if (FAILED(CoCreateGuid(&id)) || !StringFromGUID2(id, suffix, _countof(suffix)))
        return false;
    // Do not append a GUID to the account hash: that needlessly pushes
    // temporary paths over Windows' path limit on longer user directories.
    auto temporary = folder / suffix;
    temporary += L".tmp";
    std::ofstream out(temporary, std::ios::binary | std::ios::trunc);
    if (!out)
        return false;
    out.write(bytes.data(), static_cast<std::streamsize>(bytes.size()));
    out.close();
    if (out && MoveFileExW(temporary.c_str(), path.c_str(), MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH))
        return true;
    DeleteFileW(temporary.c_str());
    return false;
}

std::wstring AccountKey(const std::wstring& serverUrl, const std::wstring& username)
{
    std::wstring authority = NormalizeUrl(serverUrl);
    while (!authority.empty() && authority.back() == L'/')
        authority.pop_back();
    const size_t scheme = authority.find(L"://");
    const size_t path = scheme == std::wstring::npos ? std::wstring::npos : authority.find(L'/', scheme + 3);
    if (path == std::wstring::npos)
        authority = ToLower(authority);
    else
        authority = ToLower(authority.substr(0, path)) + authority.substr(path);

    // Hash a structured key so punctuation, Windows reserved names and
    // usernames on different collaboration servers cannot share a filename.
    std::string input = json::array({ WideToUtf8(authority), WideToUtf8(ToLower(Trim(username))) }).dump();
    if (input.size() > std::numeric_limits<ULONG>::max())
        return {};
    BCRYPT_ALG_HANDLE algorithm = nullptr;
    if (BCryptOpenAlgorithmProvider(&algorithm, BCRYPT_SHA256_ALGORITHM, nullptr, 0) < 0)
        return {};
    BYTE digest[32]{};
    const NTSTATUS status = BCryptHash(algorithm, nullptr, 0,
        reinterpret_cast<PUCHAR>(input.data()), static_cast<ULONG>(input.size()),
        digest, static_cast<ULONG>(sizeof(digest)));
    BCryptCloseAlgorithmProvider(algorithm, 0);
    if (status < 0)
        return {};
    constexpr wchar_t hex[] = L"0123456789abcdef";
    std::wstring key;
    key.reserve(sizeof(digest) * 2);
    for (BYTE byte : digest) {
        key.push_back(hex[byte >> 4]);
        key.push_back(hex[byte & 15]);
    }
    return key;
}
} // namespace

json ReadDeviceSettings()
{
    return ReadDocument(GetSettingsPath());
}

const json& SettingsValues(const json& document)
{
    const auto nested = document.find("settings");
    return nested != document.end() && nested->is_object() ? *nested : document;
}

bool UpdateDeviceSettings(const std::function<void(json&)>& update)
{
    try {
        const DeviceSettingsLock lock;
        if (!lock)
            return false;
        const auto path = GetSettingsPath();
        auto document = ReadDocument(path);
        update(document);
        return WriteDocument(path, document);
    }
    catch (...) {
        return false;
    }
}

std::wstring LoadConfiguredServerBaseUrl()
{
    const auto document = ReadDeviceSettings();
    const auto& values = SettingsValues(document);
    const auto stored = values.find("serverBaseUrl");
    if (stored != values.end() && stored->is_string()) {
        std::wstring url = NormalizeUrl(Utf8ToWide(stored->get_ref<const std::string&>()));
        while (!url.empty() && url.back() == L'/')
            url.pop_back();
        const auto lower = ToLower(url);
        if (!url.empty() && lower != L"http://localhost:8080" && lower != L"https://localhost:8080" &&
            lower != L"http://213.254.181.35:8080" && lower != L"https://213.254.181.35:8080")
            return url;
    }
    return kDefaultCollaborationServerUrl;
}

bool SaveConfiguredServerBaseUrl(const std::wstring& url)
{
    return UpdateDeviceSettings([&](json& document) {
        auto nested = document.find("settings");
        json& values = nested != document.end() && nested->is_object() ? *nested : document;
        values["serverBaseUrl"] = WideToUtf8(url);
    });
}

LocalUserSettings::LocalUserSettings(const ClientSession& session)
{
    try {
        const auto folder = GetSettingsPath().parent_path() / L"user-settings";
        if (session.offlineMode) {
            m_path = folder / L"offline.json";
        }
        else if (IsOnlineSession(session) && !Trim(session.username).empty()) {
            const auto key = AccountKey(session.serverBaseUrl.empty() ? LoadConfiguredServerBaseUrl() : session.serverBaseUrl,
                session.username);
            if (!key.empty()) {
                m_path = folder / (key + L".json");
                m_canImportLegacy = ToLower(Trim(session.position)) != L"observer";
            }
        }
    }
    catch (...) {
        m_path.clear();
    }
}

LocalUserSettings::Loaded LocalUserSettings::Load() const
{
    const auto empty = Loaded{ json::object(), false };
    if (m_path.empty())
        return empty;

    try {
        if (std::filesystem::exists(m_path))
            return { ReadDocument(m_path), false };
        if (!m_canImportLegacy)
            return empty;

        const DeviceSettingsLock lock;
        if (!lock)
            return empty;
        if (std::filesystem::exists(m_path))
            return { ReadDocument(m_path), false };

        const auto devicePath = GetSettingsPath();
        auto legacy = ReadDocument(devicePath);
        const auto& values = SettingsValues(legacy);
        bool hasPreferences = legacy.contains("mapColourProfiles");
        for (auto it = values.begin(); it != values.end() && !hasPreferences; ++it) {
            const auto& key = it.key();
            hasPreferences = key != "serverBaseUrl" && key != "version" && key != "settings" &&
                key != "loginRemember" && key != kLastLoginPodKey && key != "legacyUserSettingsOwner";
        }
        if (!hasPreferences)
            return empty;

        constexpr char claim[] = "legacyUserSettingsOwner";
        const auto filename = WideToUtf8(m_path.filename().wstring());
        auto owner = legacy.find(claim);
        if (owner != legacy.end()) {
            if (!owner->is_string() || owner->get_ref<const std::string&>() != filename)
                return empty;
        }
        else {
            // Claim the previously unowned settings before importing. A failed
            // account write can then be retried by this account only.
            legacy[claim] = filename;
            if (!WriteDocument(devicePath, legacy))
                return empty;
        }

        // The caller reads only known settings and saves a fresh account
        // document. Never copy the device file (or its sign-in data) verbatim.
        return { std::move(legacy), true };
    }
    catch (...) {
        return empty;
    }
}

bool LocalUserSettings::Save(const json& document) const
{
    try {
        return WriteDocument(m_path, document);
    }
    catch (...) {
        return false;
    }
}

std::filesystem::path LocalUserSettings::IncidentReadStatePath() const
{
    if (m_path.empty())
        return {};
    // Use the same account identity, but keep frequent feed writes separate
    // from preferences and the Remote Settings workflow.
    return m_path.parent_path() / L"incident-read" / m_path.filename();
}

json LocalUserSettings::LoadIncidentReadState() const
{
    try {
        const auto path = IncidentReadStatePath();
        if (!path.empty())
            return ReadDocument(path);
    }
    catch (...) {
    }
    return json::object();
}

bool LocalUserSettings::SaveIncidentReadState(const json& document) const
{
    try {
        return WriteDocument(IncidentReadStatePath(), document);
    }
    catch (...) {
        return false;
    }
}

json SharedOperationalSettings(const json& values)
{
    constexpr const char* keys[]{
        "trafficScotlandEnabled", "trafficScotlandIncidentsUrl", "refreshIntervalText", "refreshIntervalMs",
        "templateShorthand", "roadReportTemplates", "earthquakeReportTemplates", "weatherSystemReportTemplates",
        "weatherWarningReportTemplates", "floodReportTemplates", "incidentNotifyRoads",
        "incidentNotifyRoadExclusions", "incidentNotifyLaneThresholdText", "incidentNotifyLaneThreshold",
        "incidentNotifyDelayThresholdText", "incidentNotifyDelayThresholdMinutes", "incidentNotifyThresholdUseOr",
        "incidentIgnoreUpdates", "incidentNotifyReasonExclusions", "incidentNotifyLocationExclusions",
        "incidentNotificationRegions", "earthquakeNotificationMagnitudeText", "earthquakeNotificationMagnitude",
        "earthquakeNotificationTimeText", "earthquakeNotificationUseDateFilter", "earthquakeNotificationPeriodText",
        "earthquakeNotificationPopulatedRadiusText", "earthquakeNotificationPopulatedRadiusMiles",
        "earthquakeNotificationPopulatedRadiusKm", "earthquakeNotificationMinimumPopulationText",
        "earthquakeNotificationMinimumPopulation", "earthquakePopulatedRadiusMilesPerMagnitudeTenthText",
        "earthquakePopulatedRadiusMilesPerMagnitudeTenth", "weatherSystemNotificationWindText",
        "weatherSystemNotificationWindMph"
    };
    json shared = json::object();
    if (values.is_object()) {
        for (const char* key : keys) {
            const auto value = values.find(key);
            if (value != values.end())
                shared[key] = *value;
        }
    }
    return shared;
}
