#include "data/weather/weather_radar.h"
#include "core/common.h"
#include <cwchar>

namespace weather_radar
{
int64_t LatestObservation(std::string_view catalog, int64_t now)
{
    if (catalog.size() > 64 * 1024)
        return 0;
    const auto document = json::parse(catalog.begin(), catalog.end(), nullptr, false);
    if (!document.is_object())
        return 0;
    const auto radar = document.find("radar");
    if (radar == document.end() || !radar->is_object())
        return 0;
    const auto past = radar->find("past");
    if (past == radar->end() || !past->is_array())
        return 0;

    int64_t newest = 0;
    for (const auto& frame : *past) {
        if (!frame.is_object())
            continue;
        const auto time = frame.find("time");
        const auto path = frame.find("path");
        if (time == frame.end() || !time->is_number_integer() ||
            path == frame.end() || !path->is_string())
            continue;
        const auto timestamp = time->get<int64_t>();
        if (timestamp > newest && timestamp <= now &&
            path->get_ref<const std::string&>() == "/v2/radar/" + std::to_string(timestamp))
        {
            newest = timestamp;
        }
    }
    return newest;
}

bool IsFresh(int64_t timestamp, int64_t now)
{
    return timestamp > 0 && timestamp <= now && now - timestamp < kMaxFrameAgeSeconds;
}

std::wstring TileUrl(int64_t timestamp, int zoom, int x, int y)
{
    // Don't use a server-supplied host or routing path.
    return L"https://api.librewxr.net/v2/radar/" + std::to_wstring(timestamp) + L"/256/" +
        std::to_wstring(zoom) + L"/" + std::to_wstring(x) + L"/" + std::to_wstring(y) + L"/2/1_0.png";
}

std::wstring ObservationTimeUtc(int64_t timestamp)
{
    const auto time = static_cast<std::time_t>(timestamp);
    std::tm utc{};
    wchar_t buffer[32]{};
    if (gmtime_s(&utc, &time) == 0)
        std::wcsftime(buffer, _countof(buffer), L"%H:%M UTC", &utc);
    return buffer;
}
}
