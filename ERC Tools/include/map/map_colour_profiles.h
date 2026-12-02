#pragma once

#include "core/common.h"
#include <array>
#include <string_view>

struct MapPaintColour
{
    float r, g, b, a;

    static constexpr MapPaintColour FromRgb(unsigned rgb, float alpha = 1.0f)
    {
        return { ((rgb >> 16) & 255) / 255.0f, ((rgb >> 8) & 255) / 255.0f,
            (rgb & 255) / 255.0f, alpha };
    }

    constexpr D2D1_COLOR_F D2DColour() const { return { r, g, b, a }; }

    COLORREF ColourRef() const
    {
        return RGB(static_cast<int>(r * 255.0f + 0.5f),
            static_cast<int>(g * 255.0f + 0.5f), static_cast<int>(b * 255.0f + 0.5f));
    }

    MapPaintColour WithColourRef(COLORREF colour) const
    {
        return { GetRValue(colour) / 255.0f, GetGValue(colour) / 255.0f, GetBValue(colour) / 255.0f, a };
    }

    bool operator==(const MapPaintColour&) const = default;
};

// Only geographic styling lives here. Incident severities, warning levels,
// road-number shield classes, and the interface keep their own colours.
struct MapColourPalette
{
    MapPaintColour water;
    MapPaintColour land;
    MapPaintColour boundaries;
    MapPaintColour grid;
    MapPaintColour roads;
    MapPaintColour roadOutline;
    MapPaintColour placeMarker;
    MapPaintColour placeLabel;
    MapPaintColour placeText;

    MapPaintColour PlaceGlow() const
    {
        return { std::min(1.0f, placeMarker.r + 0.17f), std::min(1.0f, placeMarker.g + 0.16f),
            std::min(1.0f, placeMarker.b + 0.15f), 0.10f };
    }

    bool SameBakedColours(const MapColourPalette& other) const
    {
        return land == other.land && boundaries == other.boundaries &&
            roads == other.roads && roadOutline == other.roadOutline;
    }

    bool operator==(const MapColourPalette&) const = default;
};

inline constexpr MapColourPalette kClassicMapColours{
    { 0.80f, 0.91f, 0.98f, 1.0f },
    { 0.30f, 0.55f, 0.25f, 0.18f },
    { 0.12f, 0.28f, 0.12f, 0.92f },
    { 0.35f, 0.35f, 0.35f, 1.0f },
    { 0.96f, 0.97f, 0.84f, 0.88f },
    { 0.11f, 0.19f, 0.24f, 0.70f },
    { 0.55f, 0.62f, 0.69f, 0.72f },
    { 0.06f, 0.10f, 0.15f, 0.64f },
    { 0.96f, 0.98f, 1.00f, 0.82f }
};

enum class MapColourProfile { Classic, Daylight, Night, HighContrast, Custom };

struct MapColourProfileInfo
{
    const char* key;
    const wchar_t* name;
    MapColourPalette colours;
};

inline constexpr std::array kMapColourProfiles{
    MapColourProfileInfo{ "classic", L"Classic", kClassicMapColours },
    MapColourProfileInfo{ "daylight", L"Daylight", {
        MapPaintColour::FromRgb(0xC7DDED), MapPaintColour::FromRgb(0xF2EADD, 0.76f),
        MapPaintColour::FromRgb(0x536B66, 0.92f), MapPaintColour::FromRgb(0x6F8593, 0.60f),
        MapPaintColour::FromRgb(0xFFF8E4, 0.96f), MapPaintColour::FromRgb(0x756747, 0.88f),
        MapPaintColour::FromRgb(0x68717D, 0.78f), MapPaintColour::FromRgb(0x2C3B48, 0.88f),
        MapPaintColour::FromRgb(0xFFF8EF, 0.96f) } },
    MapColourProfileInfo{ "night", L"Night", {
        MapPaintColour::FromRgb(0x122130), MapPaintColour::FromRgb(0x323B40, 0.82f),
        MapPaintColour::FromRgb(0x80949E, 0.93f), MapPaintColour::FromRgb(0x516474, 0.60f),
        MapPaintColour::FromRgb(0xD1C6AD, 0.94f), MapPaintColour::FromRgb(0x151A22, 0.90f),
        MapPaintColour::FromRgb(0xA2B5BE, 0.82f), MapPaintColour::FromRgb(0x182530, 0.88f),
        MapPaintColour::FromRgb(0xECF6FF, 0.96f) } },
    MapColourProfileInfo{ "highContrast", L"High Contrast", {
        MapPaintColour::FromRgb(0xB5D5EF), MapPaintColour::FromRgb(0xF5F2DF, 0.88f),
        MapPaintColour::FromRgb(0x283342, 0.98f), MapPaintColour::FromRgb(0x647486, 0.68f),
        MapPaintColour::FromRgb(0xFFFDFC, 0.98f), MapPaintColour::FromRgb(0x313949, 0.98f),
        MapPaintColour::FromRgb(0x303849, 0.88f), MapPaintColour::FromRgb(0x1D2734, 0.94f),
        MapPaintColour::FromRgb(0xFFFFFF) } },
    MapColourProfileInfo{ "custom", L"Custom", kClassicMapColours }
};

struct MapColourSlot
{
    const char* key;
    const wchar_t* label;
    MapPaintColour MapColourPalette::* member;
};

inline constexpr std::array kMapColourSlots{
    MapColourSlot{ "water", L"Water", &MapColourPalette::water },
    MapColourSlot{ "land", L"Land tint", &MapColourPalette::land },
    MapColourSlot{ "boundaries", L"Coastlines and borders", &MapColourPalette::boundaries },
    MapColourSlot{ "grid", L"Map grid", &MapColourPalette::grid },
    MapColourSlot{ "roads", L"Road centre", &MapColourPalette::roads },
    MapColourSlot{ "roadOutline", L"Road outline", &MapColourPalette::roadOutline },
    MapColourSlot{ "placeMarker", L"Place marker", &MapColourPalette::placeMarker },
    MapColourSlot{ "placeLabel", L"Place label background", &MapColourPalette::placeLabel },
    MapColourSlot{ "placeText", L"Place label text", &MapColourPalette::placeText }
};

struct MapColourProfileState
{
    MapColourProfile active = MapColourProfile::Classic;
    MapColourPalette custom = kClassicMapColours;

    const MapColourPalette& Palette() const
    {
        return active == MapColourProfile::Custom ? custom : kMapColourProfiles[static_cast<size_t>(active)].colours;
    }

    bool operator==(const MapColourProfileState&) const = default;
};

inline MapColourProfileState ReadMapColourProfiles(const json& value)
{
    MapColourProfileState state;
    if (!value.is_object())
        return state;

    const auto active = value.find("active");
    if (active != value.end() && active->is_string()) {
        const auto& key = active->get_ref<const std::string&>();
        for (size_t i = 0; i < kMapColourProfiles.size(); ++i) {
            if (key == kMapColourProfiles[i].key) {
                state.active = static_cast<MapColourProfile>(i);
                break;
            }
        }
    }

    const auto custom = value.find("custom");
    if (custom != value.end() && custom->is_object()) {
        for (const auto& slot : kMapColourSlots) {
            const auto colour = custom->find(slot.key);
            if (colour == custom->end() || !colour->is_array() || colour->size() != 4)
                continue;
            std::array<float, 4> channels{};
            bool valid = true;
            for (size_t i = 0; i < channels.size(); ++i) {
                if (!(*colour)[i].is_number()) {
                    valid = false;
                    break;
                }
                const double channel = (*colour)[i].get<double>();
                if (!std::isfinite(channel) || channel < 0.0 || channel > 1.0) {
                    valid = false;
                    break;
                }
                channels[i] = static_cast<float>(channel);
            }
            if (valid)
                state.custom.*slot.member = { channels[0], channels[1], channels[2], channels[3] };
        }
    }
    return state;
}

inline json WriteMapColourProfiles(const MapColourProfileState& state)
{
    json custom = json::object();
    for (const auto& slot : kMapColourSlots) {
        const auto& colour = state.custom.*slot.member;
        custom[slot.key] = { colour.r, colour.g, colour.b, colour.a };
    }
    return { { "active", kMapColourProfiles[static_cast<size_t>(state.active)].key }, { "custom", std::move(custom) } };
}
