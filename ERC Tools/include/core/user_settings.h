#pragma once

#include "net/auth_session.h"

inline constexpr wchar_t kDefaultCollaborationServerUrl[] = L"http://213.254.181.35:8081";
inline constexpr char kLastLoginPodKey[] = "lastLoginPod";

// Device-level settings are available before an ERC account is signed in.
json ReadDeviceSettings();
const json& SettingsValues(const json& document);
bool UpdateDeviceSettings(const std::function<void(json&)>& update);
std::wstring LoadConfiguredServerBaseUrl();
bool SaveConfiguredServerBaseUrl(const std::wstring& url);

class LocalUserSettings
{
public:
    struct Loaded
    {
        json document;
        bool importedLegacy = false;
    };

    explicit LocalUserSettings(const ClientSession& session);
    Loaded Load() const;
    bool Save(const json& document) const;
    json LoadIncidentReadState() const;
    bool SaveIncidentReadState(const json& document) const;

private:
    std::filesystem::path IncidentReadStatePath() const;
    std::filesystem::path m_path;
    bool m_canImportLegacy = false;
};

// The explicit Remote Settings workflow shares operational rules, not a
// signed-in user's appearance, layout, filters, or local device choices.
json SharedOperationalSettings(const json& values);
