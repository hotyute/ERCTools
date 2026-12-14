#pragma once

#include <nlohmann/json.hpp>
#include <array>
#include <optional>
#include <string_view>

namespace incident_reads
{
// Order is intentional: seeing a new item beats an initial baseline, and a
// deliberate selection beats both. Merges never make a read incident unread.
enum class Status : int { Baseline = 0, Unread = 1, Read = 2 };

struct Feed
{
    const char* tab;
    const char* source;
};

inline constexpr std::array<Feed, 6> Feeds{{
    { "roads", "roads" }, { "roads", "traffic_scotland" },
    { "earthquakes", "earthquakes" }, { "weather_systems", "weather_systems" },
    { "weather_warnings", "weather_warnings" }, { "floods", "floods" }
}};
inline constexpr size_t MaxKeysPerFeed = 4096;
inline constexpr size_t MaxKeyBytes = 1024;
inline constexpr size_t MaxRequestBytes = 16u * 1024u * 1024u;

inline std::optional<Status> DecodeStatus(const nlohmann::json& value)
{
    // Import the previous local-only format: true was unread, false was read.
    if (value.is_boolean())
        return value.get<bool>() ? Status::Unread : Status::Read;
    if (!value.is_number_integer() || value < 0 || value > 2)
        return {};
    return static_cast<Status>(value.get<int>());
}

inline bool ValidKey(std::string_view key)
{
    return !key.empty() && key.size() <= MaxKeyBytes;
}

inline const nlohmann::json* FindFeed(
    const nlohmann::json& document, const Feed& feed, const char* section = "tabs")
{
    const auto root = document.find(section);
    if (root == document.end() || !root->is_object())
        return nullptr;
    const auto tab = root->find(feed.tab);
    if (tab == root->end() || !tab->is_object())
        return nullptr;
    const auto source = tab->find(feed.source);
    return source != tab->end() && source->is_object() ? &*source : nullptr;
}
}
