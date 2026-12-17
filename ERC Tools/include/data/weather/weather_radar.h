#pragma once

#include <cstdint>
#include <string>
#include <string_view>

namespace weather_radar
{
// LibreWXR's public, attributed observed-radar catalog. Forecast frames are not used.
inline constexpr wchar_t kProviderUrl[] = L"https://librewxr.net/";
inline constexpr wchar_t kCatalogUrl[] = L"https://api.librewxr.net/public/weather-maps.json";
inline constexpr int kTileSize = 256;
inline constexpr int kMaxNativeZoom = 12;
inline constexpr int64_t kMaxFrameAgeSeconds = 30 * 60;

int64_t LatestObservation(std::string_view catalog, int64_t now);
bool IsFresh(int64_t timestamp, int64_t now);
std::wstring TileUrl(int64_t timestamp, int zoom, int x, int y);
std::wstring ObservationTimeUtc(int64_t timestamp);
}
