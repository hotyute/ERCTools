// =================================================================================
// FILE: map_view.cpp
// =================================================================================

#include "map/map_view.h"
#include "app/app_state.h"
#include "net/http.h"
#include "map/map_overlay_animation.h"
#include "map/map_overlay_ui.h"
#include "data/parsers/parsing.h"
#include "data/roads/road_data.h"
#include "audio/sound_cues.h"
#include "core/util.h"
#include "data/weather/weather_intensity.h"
#include "data/weather/weather_radar.h"

static double MapPerformanceTimeMs()
{
    static const double ticksToMilliseconds = []() {
        LARGE_INTEGER frequency{};
        QueryPerformanceFrequency(&frequency);
        return frequency.QuadPart > 0
            ? 1000.0 / static_cast<double>(frequency.QuadPart)
            : 0.0;
        }();
    LARGE_INTEGER counter{};
    QueryPerformanceCounter(&counter);
    return static_cast<double>(counter.QuadPart) * ticksToMilliseconds;
}

struct TileKey
{
    int z{};
    int x{};
    int y{};
    int64_t radarTime{}; // Zero identifies a base-map tile.
};

inline bool operator==(const TileKey& a, const TileKey& b) noexcept
{
    return a.z == b.z && a.x == b.x && a.y == b.y && a.radarTime == b.radarTime;
}

struct TileKeyHash
{
    std::size_t operator()(const TileKey& k) const noexcept
    {
        std::size_t h1 = std::hash<int>{}(k.z);
        std::size_t h2 = std::hash<int>{}(k.x);
        std::size_t h3 = std::hash<int>{}(k.y);
        const auto frame = k.radarTime ? std::hash<int64_t>{}(k.radarTime) : 0;
        return h1 ^ (h2 << 1) ^ (h3 << 2) ^ (frame << 3);
    }
};

struct TileEntry
{
    std::mutex mutex;
    bool loading = false;
    bool ready = false;
    bool failed = false;
    ULONGLONG lastAttemptMs = 0;
    ULONGLONG lastUsedMs = 0;
    std::vector<BYTE> bytes;
    ComPtr<ID2D1Bitmap> bitmap;
};

struct RadarCatalogRequest
{
    int64_t observedTime = 0;
    std::atomic<bool> ready{ false };
};

struct BoundarySegment
{
    GeoPoint a;
    GeoPoint b;
    double minLat = 0.0;
    double maxLat = 0.0;
    double minLon = 0.0;
    double maxLon = 0.0;
};

struct BoundaryLod
{
    std::vector<GeoPoint> points;
    std::vector<BoundarySegment> segmentsByMinLat;
    ComPtr<ID2D1PathGeometry> fillGeometry;
    int fillGeometryZoom = -1;
    double geometryMinX = 0.0;
    double geometryMaxX = 0.0;
    double geometryMinY = 0.0;
    double geometryMaxY = 0.0;
    double minLat = 0.0;
    double maxLat = 0.0;
    double minLon = 0.0;
    double maxLon = 0.0;
};

struct BoundaryRing
{
    std::vector<GeoPoint> points;
    std::vector<BoundarySegment> segmentsByMinLat;
    ComPtr<ID2D1PathGeometry> fillGeometry;
    int fillGeometryZoom = -1;
    double geometryMinX = 0.0;
    double geometryMaxX = 0.0;
    double geometryMinY = 0.0;
    double geometryMaxY = 0.0;
    double minLat = 0.0;
    double maxLat = 0.0;
    double minLon = 0.0;
    double maxLon = 0.0;
    bool ireland = false;
    std::vector<BoundaryLod> worldLods;
};

struct BoundaryRenderSource
{
    const std::vector<BoundarySegment>* segments = nullptr;
    double minLat = 0.0;
    double maxLat = 0.0;
    double minLon = 0.0;
    double maxLon = 0.0;
};

struct SceneTileKey
{
    int z = 0;
    int x = 0;
    int y = 0;
    bool world = false;
    bool irelandVisible = true;
};

inline bool operator==(const SceneTileKey& a, const SceneTileKey& b) noexcept
{
    return a.z == b.z && a.x == b.x && a.y == b.y &&
        a.world == b.world && a.irelandVisible == b.irelandVisible;
}

struct SceneTileKeyHash
{
    std::size_t operator()(const SceneTileKey& k) const noexcept
    {
        std::size_t h1 = std::hash<int>{}(k.z);
        std::size_t h2 = std::hash<int>{}(k.x);
        std::size_t h3 = std::hash<int>{}(k.y);
        std::size_t h4 = std::hash<bool>{}(k.world);
        std::size_t h5 = std::hash<bool>{}(k.irelandVisible);
        return h1 ^ (h2 << 1) ^ (h3 << 2) ^ (h4 << 3) ^ (h5 << 4);
    }
};

struct SceneTileEntry
{
    bool loading = false;
    bool failed = false;
    ULONGLONG lastUsedMs = 0;
    ULONGLONG lastAttemptMs = 0;
    ComPtr<ID2D1Bitmap> bitmap;
};

struct CachedRoadLabelPlacement
{
    std::wstring key;
    std::wstring label;
    D2D1_RECT_F badgeRect{};
    D2D1_RECT_F collisionRect{};
};

struct CachedRoadLabelSegment
{
    WorldPoint a{};
    WorldPoint b{};
};

struct CachedRoadLabelGroup
{
    std::wstring key;
    std::wstring label;
    float badgeWidth = 0.0f;
    std::vector<CachedRoadLabelSegment> segments;
};

struct CachedWeatherWarningPolygon
{
    size_t warningIndex = 0;
    size_t areaIndex = 0;
    ComPtr<ID2D1PathGeometry> geometry;
    ComPtr<ID2D1PathGeometry> exclusionMask;
    std::vector<D2D1_POINT_2F> vertices;
    std::vector<size_t> ringEnds;
    D2D1_RECT_F localBounds{};
    D2D1_RECT_F exclusionBounds{};
};

struct WeatherWarningGeometryCache
{
    bool valid = false;
    WorldPoint originWorld{};
    std::vector<CachedWeatherWarningPolygon> entries;
};

struct WeatherWarningHit
{
    std::wstring id;
    std::optional<GeoPoint> areaAnchor;

    bool operator==(const WeatherWarningHit&) const = default;
};

struct WeatherForecastHit
{
    size_t systemIndex;
    std::optional<size_t> trackIndex; // No index for the summary forecast position.

    bool operator==(const WeatherForecastHit&) const = default;
};

struct WeatherWarningMarkerPlacement
{
    size_t warningIndex = 0;
    std::optional<GeoPoint> areaAnchor;
    D2D1_POINT_2F center{};
    float radius = 13.0f;
    size_t areaCount = 1;
    D2D1_RECT_F badge{};

    bool HasBadge() const { return badge.right > badge.left; }
};

struct WeatherWarningBadgeText
{
    std::wstring text;
    float width = 0.0f;
};

enum class WeatherWarningColourClass : uint8_t
{
    Yellow,
    Amber,
    Red
};

struct WeatherWarningTileSnapshot
{
    WeatherWarningColourClass colour = WeatherWarningColourClass::Yellow;
    WeatherWarningPolygon polygon;
    double minLat = 0.0;
    double maxLat = 0.0;
    double minLon = 0.0;
    double maxLon = 0.0;
};

static bool RoadDepictionLabelMatches(const std::wstring& a, const std::wstring& b)
{
    std::wstring left = ToLower(Trim(a));
    std::wstring right = ToLower(Trim(b));
    return !left.empty() && left == right;
}

static bool IsRoadDepictionHidden(const std::vector<std::wstring>& hiddenRoadLabels, const std::wstring& label)
{
    for (const std::wstring& hidden : hiddenRoadLabels) {
        if (RoadDepictionLabelMatches(hidden, label))
            return true;
    }
    return false;
}

static bool IsRoadDepictionHidden(const std::unordered_set<std::wstring>& hiddenRoadLabels, const std::wstring& label)
{
    for (const std::wstring& hidden : hiddenRoadLabels) {
        if (RoadDepictionLabelMatches(hidden, label))
            return true;
    }
    return false;
}

static std::unordered_set<std::wstring> NormalizeRoadDepictionHiddenLabels(const std::unordered_set<std::wstring>& hiddenRoadLabels)
{
    std::unordered_set<std::wstring> normalized;
    normalized.reserve(hiddenRoadLabels.size());
    for (const std::wstring& hidden : hiddenRoadLabels) {
        std::wstring key = ToLower(Trim(hidden));
        if (!key.empty())
            normalized.insert(std::move(key));
    }
    return normalized;
}

static bool IsRoadDepictionHiddenFast(const std::unordered_set<std::wstring>& normalizedHiddenRoadLabels, const RoadDepictionRoute& route)
{
    if (normalizedHiddenRoadLabels.empty())
        return false;
    if (!route.normalizedLabel.empty())
        return normalizedHiddenRoadLabels.find(route.normalizedLabel) != normalizedHiddenRoadLabels.end();
    return normalizedHiddenRoadLabels.find(ToLower(Trim(route.label))) != normalizedHiddenRoadLabels.end();
}

static HRESULT CreateRoundedRoadStrokeStyle(ID2D1Factory* factory, ID2D1StrokeStyle** styleOut)
{
    if (!factory || !styleOut)
        return E_INVALIDARG;

    *styleOut = nullptr;
    const D2D1_STROKE_STYLE_PROPERTIES properties = D2D1::StrokeStyleProperties(
        D2D1_CAP_STYLE_ROUND,
        D2D1_CAP_STYLE_ROUND,
        D2D1_CAP_STYLE_ROUND,
        D2D1_LINE_JOIN_ROUND,
        10.0f,
        D2D1_DASH_STYLE_SOLID,
        0.0f);
    return factory->CreateStrokeStyle(&properties, nullptr, 0, styleOut);
}

// Tile/cache tuning.
constexpr int kMaxConcurrentTileDownloads = 6;
constexpr int kMaxConcurrentRadarTileDownloads = 4;
constexpr UINT kRadarRefreshIntervalMs = 2 * 60 * 1000;
constexpr size_t kMaxTileCacheEntries = 768;
constexpr int kMaxFallbackTileZoomDelta = 1;
constexpr int kMaxTileBitmapDecodesPerFrame = 3;
constexpr int kMaxInteractiveTileRequestsPerFrame = 2;
constexpr int kAlertFocusZoom = 9;

// Interaction timing.
constexpr UINT_PTR kInteractionIdleTimer = 1;
constexpr UINT_PTR kOverlayAnimationTimer = 2;
constexpr UINT_PTR kSceneCacheRefreshTimer = 3;
constexpr UINT_PTR kCountdownTimer = 4;
constexpr UINT_PTR kPrivateUnreadPulseTimer = 5;
constexpr UINT_PTR kCommsIndicatorPulseTimer = 6;
constexpr UINT_PTR kRadarRefreshTimer = 7;
constexpr UINT WM_APP_SCENE_CACHE_READY = WM_APP + 60;
constexpr UINT WM_APP_SCENE_TILE_READY = WM_APP + 61;
constexpr UINT WM_APP_WEATHER_WARNING_TILE_READY = WM_APP + 62;
constexpr UINT WM_APP_RADAR_CATALOG_READY = WM_APP + 63;
constexpr UINT kInteractionIdleMs = 120;
constexpr UINT kOverlayAnimationMs = 220;
constexpr UINT kSceneCacheRefreshMs = 450;
constexpr UINT kSceneCacheMinRebuildIntervalMs = 1200;

// Map styling.
constexpr float kOverlayUiMargin = 12.0f;
constexpr float kOverlayUiPadding = 14.0f;
constexpr float kOverlayUiGap = 10.0f;
constexpr float kOverlayTogglePadding = 8.0f;
constexpr float kOverlayToggleSize = 28.0f;
constexpr float kNotificationScrollStep = 56.0f;
constexpr float kMapControlsWidth = 274.0f;
constexpr float kMapControlsHeight = 136.0f;
constexpr float kNoteBubbleWidth = 204.0f;
constexpr float kNoteBubbleHeight = 64.0f;
constexpr float kNoteBubbleMaxHeight = 154.0f;
constexpr float kNoteEditorWidth = 300.0f;
constexpr float kNoteEditorMinHeight = 144.0f;

// Boundary rendering.
constexpr double kBoundaryDrawMarginPixels = 512.0;
constexpr int kSceneCachePanMarginPixels = 1024;
constexpr int kSceneCacheMaxScaledZoomDelta = 0;
constexpr int kSceneTileSize = 512;
constexpr size_t kMaxSceneTileCacheEntries = 256;
constexpr int kMaxSceneTileBuildsInFlight = 2;
constexpr int kMaxSceneTileRequestsPerPaint = 4;
constexpr int kSceneTilePrefetchMarginTiles = 1;
constexpr size_t kMaxWeatherWarningTileCacheEntries = 128;
constexpr int kMaxWeatherWarningTileBuildsInFlight = 2;
constexpr int kMaxWeatherWarningTileRequestsPerPaint = 4;
constexpr int kFullBoundaryMaxZoom = 7;
constexpr int kWorldCachedGeographyMaxZoom = 7;
constexpr int kWorldGeometryFillMaxZoom = 13;
constexpr double kWorldLodDetailToleranceDegrees = 0.012;
constexpr double kWorldLodMidToleranceDegrees = 0.035;
constexpr double kWorldLodFarToleranceDegrees = 0.09;
constexpr double kWorldLodGlobalToleranceDegrees = 0.22;

std::atomic<int> g_activeTileDownloads{ 0 };
std::atomic<int> g_activeRadarTileDownloads{ 0 };

template <typename Fn>
static void ScheduleMapTask(Fn&& fn)
{
    std::thread(std::forward<Fn>(fn)).detach();
}

// ============================================================
// MapView
// ============================================================

class MapView::Impl
{
    enum class NoteEditorMode
    {
        None,
        New,
        Edit
    };

    enum class OverlayInputFocus
    {
        None,
        NoteEditor,
        ResponderChat,
        PrivateChat,
        Countdown,
        RoadSearch,
        AllIncidents,
        RoadDepictions
    };

    enum class OverlayPanelKind
    {
        None,
        MapControls,
        Countdown,
        RoadIncidents,
        AllIncidents,
        RoadDepictions,
        Notification,
        Users,
        PrivateChat,
        ResponderChat,
        Comms,
        Fps,
        NoteEditor
    };

    struct PolygonPointHit
    {
        bool hit = false;
        size_t polygonIndex = static_cast<size_t>(-1);
        size_t pointIndex = static_cast<size_t>(-1);
    };

    enum class MapContextAction { AddNote, MarkAsRead, ToggleExclusion };

    struct MapContextMenu
    {
        struct Item
        {
            MapContextAction action;
            const wchar_t* label;
        };

        std::wstring sourceType;
        std::wstring id;
        bool excluded = false;
        AllIncidentsTab unreadTab = AllIncidentsTab::Count;
        std::wstring unreadKey;
        std::optional<GeoPoint> noteAnchor;
        D2D1_RECT_F bounds{};
        std::vector<Item> items;
    };

public:
    using SelectCallback = std::function<void(const std::wstring&)>;
    using NoteCreateCallback = std::function<void(const std::wstring& text, double lat, double lon)>;
    using NoteUpdateCallback = std::function<void(size_t index, const std::wstring& text)>;
    using NoteDeleteCallback = std::function<void(size_t index)>;
    using PolygonPointCallback = std::function<void(double lat, double lon)>;
    using PolygonPointMoveCallback = std::function<void(size_t polygonIndex, size_t pointIndex, double lat, double lon)>;
    using PolygonPointDeleteCallback = std::function<void(size_t polygonIndex, size_t pointIndex)>;
    using PolygonClearCallback = std::function<void(size_t polygonIndex)>;
    using NotificationHistoryClearCallback = std::function<void()>;
    using NotificationHistoryActivateCallback = std::function<void(const AppNotification&)>;
    using NotificationHistoryDeleteCallback = std::function<void(size_t index)>;
    using NotificationHistoryActionCallback = std::function<void(const AppNotification&, const std::wstring& action)>;
    using EventSelectCallback = std::function<void(const std::wstring& sourceType, const std::wstring& id)>;
    using IncidentDeselectCallback = MapView::IncidentDeselectCallback;
    using EventActionCallback = std::function<void(
        const std::wstring& sourceType,
        const std::wstring& id,
        const std::wstring& action)>;
    using ChatSendCallback = std::function<void(const std::wstring& text)>;
    using PrivateChatSendCallback = std::function<void(const std::wstring& recipientUsername, const std::wstring& text)>;
    using PrivateChatStateCallback = std::function<void(const std::wstring& recipientUsername, bool open)>;
    using CountdownPresetsChangedCallback = std::function<void(const std::array<std::wstring, 3>& presets)>;
    using ChatClearCallback = std::function<void()>;
    using ChatMessageActionCallback = std::function<void(const ChatMessage& message, const std::wstring& action)>;
    using UserActionCallback = std::function<void(const OnlineUser& user, const std::wstring& action)>;
    using PanelCloseCallback = std::function<void(const std::wstring& panelName)>;
    using MapDisplayModeCallback = std::function<void(bool displayWorldMap)>;
    using IrelandVisibilityCallback = std::function<void(bool visible)>;
    using OverlayPositionsChangedCallback = std::function<void(const MapOverlayPositions& positions)>;
    using RoadIncidentFilterCallback = std::function<void(const std::wstring& searchText, int severityIndex)>;
    using AllIncidentsSelectCallback = MapView::AllIncidentsSelectCallback;
    using AllIncidentsRefreshCallback = MapView::AllIncidentsRefreshCallback;
    using AllIncidentsReadChangedCallback = MapView::AllIncidentsReadChangedCallback;
    using RoadDepictionsCallback = MapView::RoadDepictionsCallback;

    bool Create(HWND parent, int x, int y, int w, int h)
    {
        if (!RegisterClass())
            return false;

        m_hwnd = CreateWindowExW(
            0,
            kMapClassName,
            L"",
            WS_CHILD | WS_VISIBLE | WS_CLIPCHILDREN | WS_CLIPSIBLINGS,
            x, y, w, h,
            parent,
            nullptr,
            GetModuleHandleW(nullptr),
            this);

        return m_hwnd != nullptr;
    }

    HWND Hwnd() const
    {
        return m_hwnd;
    }

    void SetSelectCallback(SelectCallback cb)
    {
        m_onSelect = std::move(cb);
    }

    void SetEventSelectCallback(EventSelectCallback cb)
    {
        m_onEventSelect = std::move(cb);
    }

    void SetIncidentDeselectCallback(IncidentDeselectCallback cb)
    {
        m_onIncidentDeselect = std::move(cb);
    }

    void SetEventActionCallback(EventActionCallback cb)
    {
        m_onEventAction = std::move(cb);
    }

    void SetNoteCreateCallback(NoteCreateCallback cb)
    {
        m_onNoteCreate = std::move(cb);
    }

    void SetNoteUpdateCallback(NoteUpdateCallback cb)
    {
        m_onNoteUpdate = std::move(cb);
    }

    void SetNoteDeleteCallback(NoteDeleteCallback cb)
    {
        m_onNoteDelete = std::move(cb);
    }

    void SetPolygonPointCallback(PolygonPointCallback cb)
    {
        m_onPolygonPoint = std::move(cb);
    }

    void SetPolygonPointMoveCallback(PolygonPointMoveCallback cb)
    {
        m_onPolygonPointMove = std::move(cb);
    }

    void SetPolygonPointDeleteCallback(PolygonPointDeleteCallback cb)
    {
        m_onPolygonPointDelete = std::move(cb);
    }

    void SetPolygonClearCallback(PolygonClearCallback cb)
    {
        m_onPolygonClear = std::move(cb);
    }

    void SetNotificationHistoryClearCallback(NotificationHistoryClearCallback cb)
    {
        m_onNotificationHistoryClear = std::move(cb);
    }

    void SetNotificationHistoryActivateCallback(NotificationHistoryActivateCallback cb)
    {
        m_onNotificationHistoryActivate = std::move(cb);
    }

    void SetNotificationHistoryDeleteCallback(NotificationHistoryDeleteCallback cb)
    {
        m_onNotificationHistoryDelete = std::move(cb);
    }

    void SetNotificationHistoryActionCallback(NotificationHistoryActionCallback cb)
    {
        m_onNotificationHistoryAction = std::move(cb);
    }

    void SetChatSendCallback(ChatSendCallback cb)
    {
        m_onChatSend = std::move(cb);
    }

    void SetPrivateChatSendCallback(PrivateChatSendCallback cb)
    {
        m_onPrivateChatSend = std::move(cb);
    }

    void SetPrivateChatStateCallback(PrivateChatStateCallback cb)
    {
        m_onPrivateChatState = std::move(cb);
    }

    void SetCountdownPresetsChangedCallback(CountdownPresetsChangedCallback cb)
    {
        m_onCountdownPresetsChanged = std::move(cb);
    }

    void SetChatClearCallback(ChatClearCallback cb)
    {
        m_onChatClear = std::move(cb);
    }

    void SetChatMessageActionCallback(ChatMessageActionCallback cb)
    {
        m_onChatMessageAction = std::move(cb);
    }

    void SetUserActionCallback(UserActionCallback cb)
    {
        m_onUserAction = std::move(cb);
    }

    void SetPanelCloseCallback(PanelCloseCallback cb)
    {
        m_onPanelClose = std::move(cb);
    }

    void SetMapDisplayModeCallback(MapDisplayModeCallback cb)
    {
        m_onMapDisplayMode = std::move(cb);
    }

    void SetIrelandVisibilityCallback(IrelandVisibilityCallback cb)
    {
        m_onIrelandVisibility = std::move(cb);
    }

    void SetOverlayPositionsChangedCallback(OverlayPositionsChangedCallback cb)
    {
        m_onOverlayPositionsChanged = std::move(cb);
    }

    void SetRoadIncidentFilterCallback(RoadIncidentFilterCallback cb)
    {
        m_onRoadIncidentFilter = std::move(cb);
    }

    void SetAllIncidentsCallbacks(AllIncidentsSelectCallback select, AllIncidentsRefreshCallback refresh,
        AllIncidentsReadChangedCallback readChanged)
    {
        m_onAllIncidentsSelect = std::move(select);
        m_onAllIncidentsRefresh = std::move(refresh);
        m_onAllIncidentsReadChanged = std::move(readChanged);
    }

    void ShowAllIncidents()
    {
        const bool layoutChanged = m_allIncidents.Show();
        BringOverlayPanelToFront(OverlayPanelKind::AllIncidents);
        SetOverlayInputFocus(OverlayInputFocus::AllIncidents);
        SetFocus(m_hwnd);
        if (layoutChanged)
            NotifyOverlayPositionsChanged();
        Invalidate();
    }

    bool AllIncidentsVisible() const { return m_allIncidents.Visible(); }

    void RestoreAllIncidentsReadState(const json& document, bool syncEnabled)
    {
        m_allIncidents.RestoreReadState(document, syncEnabled);
    }

    json AllIncidentsReadStateDocument(bool forSync) const
    {
        return m_allIncidents.ReadStateDocument(forSync);
    }

    bool MergeAllIncidentsReadState(const json& document)
    {
        if (!m_allIncidents.MergeRemoteReadState(document))
            return false;
        Invalidate();
        return true;
    }

    bool SetAllIncidentsSnapshot(AllIncidentsTab tab, const std::string& source, std::unordered_set<std::wstring> keys)
    {
        return m_allIncidents.SetIncidentSnapshot(tab, source, std::move(keys));
    }

    void SetAllIncidentsRows(AllIncidentsTab tab, std::vector<AllIncidentsRow> rows)
    {
        m_allIncidents.SetRows(tab, std::move(rows));
        Invalidate();
    }

    bool ClearAllIncidentsSelections()
    {
        if (!m_allIncidents.ClearSelections())
            return false;
        Invalidate();
        return true;
    }

    void SetRoadDepictionsCallback(RoadDepictionsCallback callback)
    {
        m_onRoadDepictions = std::move(callback);
    }

    void ShowRoadDepictions()
    {
        HideOverlayContextMenus();
        m_roadDepictions.Show();
        BringOverlayPanelToFront(OverlayPanelKind::RoadDepictions);
        SetOverlayInputFocus(OverlayInputFocus::RoadDepictions);
        SetFocus(m_hwnd);
    }

    void SetRoadDepictionChoices(std::vector<RoadDepictionChoice> choices)
    {
        m_roadDepictions.SetChoices(std::move(choices));
        if (m_roadDepictions.Visible())
            Invalidate();
    }

    void ClearRoadDepictionsInput()
    {
        m_roadDepictions.ClearInput();
        Invalidate();
    }

    void SetChatClearEnabled(bool enabled)
    {
        if (m_canClearResponderChat == enabled)
            return;

        m_canClearResponderChat = enabled;
        Invalidate();
    }

    void SetAlerts(const std::vector<TrafficAlert>& alerts)
    {
        m_alerts = alerts;
        Invalidate();
    }

    void SetIncidentOverlayVisible(bool visible)
    {
        if (m_showIncidentOverlayLabels == visible)
            return;

        m_showIncidentOverlayLabels = visible;
        Invalidate();
    }

    void SetRoadIncidentPanelAlerts(const std::vector<TrafficAlert>& alerts)
    {
        m_roadIncidentPanelAlerts = alerts;
        const float maxScroll = MaxRoadIncidentPanelScroll(BuildRoadIncidentPanelLayout(BuildViewState()));
        m_roadIncidentPanelScroll = ClampValue(m_roadIncidentPanelScroll, 0.0f, maxScroll);
        Invalidate();
    }

    void SetRoadIncidentPanelFilter(const std::wstring& searchText, int severityIndex)
    {
        m_roadIncidentSearch = searchText;
        m_roadIncidentSeverityIndex = ClampValue(severityIndex, 0, 4);
        m_roadIncidentPanelScroll = 0.0f;
        Invalidate();
    }

    void SetRoadIncidentPanelVisible(bool visible)
    {
        m_showRoadIncidentPanel = visible;
        if (!visible && m_overlayInputFocus == OverlayInputFocus::RoadSearch)
            ClearOverlayInputFocus();
        Invalidate();
    }

    void SetNotes(const std::vector<MapNote>& notes)
    {
        if (NotesEqual(m_notes, notes))
            return;

        const bool editing = m_noteEditorMode == NoteEditorMode::Edit;
        const std::wstring editingId = editing && m_noteEditorIndex < m_notes.size()
            ? m_notes[m_noteEditorIndex].id : std::wstring{};
        m_notes = notes;
        if (editing) {
            const auto note = std::find_if(m_notes.begin(), m_notes.end(), [&editingId](const MapNote& item) {
                return !editingId.empty() && item.id == editingId;
            });
            if (note == m_notes.end())
                CancelNoteEditor();
            else
                m_noteEditorIndex = static_cast<size_t>(note - m_notes.begin());
        }
        Invalidate();
    }

    void SetChatMessages(const std::vector<ChatMessage>& messages)
    {
        m_chatMessages = messages;
        Invalidate();
    }

    void SetPrivateMessages(const std::vector<PrivateMessage>& messages)
    {
        m_privateMessages = messages;
        Invalidate();
    }

    void SetPrivateMessageUnreadCounts(const std::unordered_map<std::wstring, size_t>& unreadCounts)
    {
        std::unordered_map<std::wstring, size_t> normalized;
        normalized.reserve(unreadCounts.size());
        bool increased = false;
        for (const auto& [username, count] : unreadCounts) {
            const std::wstring key = ToLower(Trim(username));
            if (key.empty() || count == 0)
                continue;
            normalized[key] += count;
            const auto old = m_privateMessageUnreadCounts.find(key);
            if (old == m_privateMessageUnreadCounts.end() || count > old->second)
                increased = true;
        }

        m_privateMessageUnreadCounts = std::move(normalized);
        if (m_privateMessageUnreadCounts.empty()) {
            m_privateUnreadPulseUntilMs = 0;
            KillTimer(m_hwnd, kPrivateUnreadPulseTimer);
        }
        else if (increased) {
            m_privateUnreadPulseUntilMs = GetTickCount64() + 6000;
            SetTimer(m_hwnd, kPrivateUnreadPulseTimer, 90, nullptr);
        }
        if (m_showCommsIndicator && !m_privateMessageUnreadCounts.empty())
            SetTimer(m_hwnd, kCommsIndicatorPulseTimer, 420, nullptr);
        else
            KillTimer(m_hwnd, kCommsIndicatorPulseTimer);
        Invalidate();
    }

    void SetOnlineUsers(const std::vector<OnlineUser>& users, bool stale)
    {
        // A refreshed list can reorder the rows while a context menu is open.
        if (m_userContextMenuVisible &&
            !std::equal(m_onlineUsers.begin(), m_onlineUsers.end(), users.begin(), users.end(),
                [](const OnlineUser& a, const OnlineUser& b) { return a.username == b.username; }))
        {
            m_userContextMenuVisible = false;
            m_userContextMenuIndex = static_cast<size_t>(-1);
        }
        m_onlineUsers = users;
        m_onlineUsersStale = stale;
        Invalidate();
    }

    void OpenPrivateChat(const OnlineUser& user)
    {
        m_privateChatUser = user;
        m_privateChatVisible = true;
        m_privateChatDraft.clear();
        m_privateChatInputFocused = false;
        const std::wstring username = ToLower(Trim(user.username));
        if (!username.empty())
            m_privateMessageUnreadCounts.erase(username);
        if (m_privateMessageUnreadCounts.empty()) {
            m_privateUnreadPulseUntilMs = 0;
            KillTimer(m_hwnd, kPrivateUnreadPulseTimer);
            KillTimer(m_hwnd, kCommsIndicatorPulseTimer);
        }
        if (m_onPrivateChatState)
            m_onPrivateChatState(user.username, true);
        Invalidate();
    }

    void SetUsersVisible(bool visible)
    {
        if (m_showUsersPanel == visible)
            return;

        m_showUsersPanel = visible;
        if (visible)
            m_usersPanelCollapsed = false;
        StartUsersPanelAnimation(visible ? 1.0f : 0.0f);
        Invalidate();
    }

    void SetNotificationPolygons(const std::vector<GeoPolygon>& polygons)
    {
        m_notificationPolygons = polygons;
        Invalidate();
    }

    void SetNotificationPolygonsVisible(bool visible)
    {
        if (m_showNotificationPolygons == visible)
            return;

        m_showNotificationPolygons = visible;
        Invalidate();
    }

    void SetActiveNotificationPolygonIndex(size_t index)
    {
        m_activeNotificationPolygonIndex = index;
        Invalidate();
    }

    void SetDraftPolygon(const std::vector<GeoPoint>& points)
    {
        m_draftPolygon = points;
        Invalidate();
    }

    void SetPolygonCaptureActive(bool active)
    {
        m_polygonCaptureActive = active;
        Invalidate();
    }

    void SetEarthquakes(const std::vector<EarthquakeEvent>& earthquakes)
    {
        m_earthquakes = earthquakes;
        Invalidate();
    }

    void SetEarthquakeOverlayVisible(bool visible)
    {
        if (m_showEarthquakeOverlayLabels == visible)
            return;

        m_showEarthquakeOverlayLabels = visible;
        Invalidate();
    }

    void SetWeatherSystems(const std::vector<WeatherSystemEvent>& systems)
    {
        m_hoveredWeatherForecast.reset();
        m_weatherSystems = systems;
        Invalidate();
    }

    void SetWeatherSystemOverlayVisible(bool visible)
    {
        if (m_showWeatherSystemOverlayLabels == visible)
            return;

        m_showWeatherSystemOverlayLabels = visible;
        Invalidate();
    }

    void SetWeatherRadarVisible(bool visible)
    {
        if (m_showWeatherRadar == visible)
            return;

        m_showWeatherRadar = visible;
        if (visible) {
            if (m_hwnd) {
                SetTimer(m_hwnd, kRadarRefreshTimer, kRadarRefreshIntervalMs, nullptr);
                RequestRadarCatalog();
            }
        }
        else {
            if (m_hwnd)
                KillTimer(m_hwnd, kRadarRefreshTimer);
            m_radarCatalogRequest.reset();
            m_latestRadarTime = 0;
            m_displayedRadarTime = 0;
            m_radarCatalogFailed = false;
            PruneRadarTiles();
        }
        Invalidate();
    }

    void SetWeatherWarnings(const std::vector<WeatherWarningEvent>& warnings)
    {
        bool geometryChanged = warnings.size() != m_weatherWarnings.size();
        bool tileVisualChanged = geometryChanged;
        if (!geometryChanged) {
            for (size_t i = 0; i < warnings.size(); ++i) {
                const WeatherWarningEvent& incoming = warnings[i];
                const WeatherWarningEvent& current = m_weatherWarnings[i];
                if (incoming.excluded != current.excluded ||
                    incoming.polygons != current.polygons)
                {
                    geometryChanged = true;
                    tileVisualChanged = true;
                    break;
                }
                if (incoming.colour != current.colour)
                    tileVisualChanged = true;
            }
        }

        m_weatherWarnings = warnings;
        m_weatherWarningMarkers.clear();
        m_weatherWarningBadgeText.clear();
        if (geometryChanged) {
            m_weatherWarningGeometryCache.valid = false;
            m_weatherWarningGeometryCache.entries.clear();
        }
        if (tileVisualChanged) {
            RebuildWeatherWarningTileSnapshots();
            ClearWeatherWarningTileCache();
        }
        Invalidate();
    }

    void SetWeatherWarningOverlayVisible(bool visible)
    {
        if (m_showWeatherWarningOverlayLabels == visible)
            return;

        m_showWeatherWarningOverlayLabels = visible;
        m_weatherWarningMarkers.clear();
        Invalidate();
    }

    void SetWeatherWarningPolygonsVisible(bool visible)
    {
        if (m_showWeatherWarningPolygons == visible)
            return;

        m_showWeatherWarningPolygons = visible;
        m_weatherWarningMarkers.clear();
        ClearWeatherWarningTileCache();
        Invalidate();
    }

    void SetFloods(const std::vector<FloodEvent>& floods)
    {
        m_floods = floods;
        Invalidate();
    }

    void SetFloodOverlayVisible(bool visible)
    {
        if (m_showFloodOverlayLabels == visible)
            return;

        m_showFloodOverlayLabels = visible;
        Invalidate();
    }

    void SetAreaLabelsVisible(bool visible)
    {
        if (m_showAreaLabels == visible)
            return;

        m_showAreaLabels = visible;
        InvalidateSceneCache();
        Invalidate();
    }

    void SetColourPalette(const MapColourPalette& palette)
    {
        if (m_mapColours == palette)
            return;

        const bool rebuildGeography = !m_mapColours.SameBakedColours(palette);
        m_mapColours = palette;
        ApplyMapColourBrushes();
        if (rebuildGeography)
            InvalidateSceneCache();
        Invalidate();
    }

    void SetRoadDepictionsVisible(bool visible)
    {
        if (m_showRoadDepictions == visible)
            return;

        m_showRoadDepictions = visible;
        InvalidateSceneCache();
        Invalidate();
    }

    std::vector<std::wstring> RoadDepictionLabels() const
    {
        std::vector<std::wstring> labels;
        std::unordered_set<std::wstring> seen;
        if (m_roadDepictionRoutes) {
            labels.reserve(m_roadDepictionRoutes->size());
            for (const RoadDepictionRoute& route : *m_roadDepictionRoutes) {
                std::wstring label = Trim(route.label);
                if (!label.empty() && seen.insert(ToLower(label)).second)
                    labels.push_back(std::move(label));
            }
        }
        std::sort(labels.begin(), labels.end());
        return labels;
    }

    bool LoadRoadDepictionsFromFile(
        const std::filesystem::path& path,
        std::wstring* errorOut = nullptr,
        const std::unordered_set<std::wstring>* allowedLabels = nullptr)
    {
        std::vector<RoadDepictionRoute> loaded;
        if (!LoadRoadDepictionRoutesFromGeoJson(path, loaded, errorOut, allowedLabels))
            return false;

        m_roadDepictionRoutes = std::make_shared<std::vector<RoadDepictionRoute>>(std::move(loaded));
        RebuildRoadLabelGeometryCaches();
        InvalidateSceneCache();
        Invalidate();
        return true;
    }

    void SetHiddenRoadDepictions(const std::unordered_set<std::wstring>& hiddenRoadLabels)
    {
        if (m_hiddenRoadDepictionIds == hiddenRoadLabels)
            return;

        m_hiddenRoadDepictionIds = hiddenRoadLabels;
        m_normalizedHiddenRoadDepictionIds = NormalizeRoadDepictionHiddenLabels(m_hiddenRoadDepictionIds);
        RebuildRoadLabelGeometryCaches();
        InvalidateSceneCache();
        Invalidate();
    }

    void SetDisplayWorldMap(bool visible)
    {
        if (m_displayWorldMap == visible)
            return;

        m_displayWorldMap = visible;
        InvalidateSceneCache();
        ResetView();
    }

    void SetFpsCounterVisible(bool visible)
    {
        if (m_showFpsCounter == visible)
            return;

        m_showFpsCounter = visible;
        m_fpsFrameCount = 0;
        m_fpsLastSampleMs = GetTickCount64();
        Invalidate();
    }

    void SetToolbarVisible(bool visible)
    {
        if (m_showToolbarPanel == visible)
            return;

        m_showToolbarPanel = visible;
        Invalidate();
    }

    void SetCountdownVisible(bool visible)
    {
        if (m_showCountdownPanel == visible)
            return;

        m_showCountdownPanel = visible;
        if (!visible && m_overlayInputFocus == OverlayInputFocus::Countdown)
            ClearOverlayInputFocus();
        if (!visible && m_countdownCompleted)
            ResetCountdown();
        else if (visible && m_countdownAttention.Active(GetTickCount64()))
            EnsureOverlayAnimationTimer();
        Invalidate();
    }

    void SetCommsIndicatorVisible(bool visible)
    {
        if (m_showCommsIndicator == visible)
            return;
        m_showCommsIndicator = visible;
        if (visible && !m_privateMessageUnreadCounts.empty())
            SetTimer(m_hwnd, kCommsIndicatorPulseTimer, 420, nullptr);
        else
            KillTimer(m_hwnd, kCommsIndicatorPulseTimer);
        Invalidate();
    }

    void SetOverlayPositions(const MapOverlayPositions& positions)
    {
        m_toolbarPanelOffsetX = positions.mapControlsX;
        m_toolbarPanelOffsetY = positions.mapControlsY;
        m_countdownPanelOffsetX = positions.countdownX;
        m_countdownPanelOffsetY = positions.countdownY;
        m_usersPanelOffsetX = positions.usersX;
        m_usersPanelOffsetY = positions.usersY;
        m_privateChatOffsetX = positions.privateChatX;
        m_privateChatOffsetY = positions.privateChatY;
        m_responderChatOffsetX = positions.responderChatX;
        m_responderChatOffsetY = positions.responderChatY;
        m_fpsCounterOffsetX = positions.fpsX;
        m_fpsCounterOffsetY = positions.fpsY;
        m_commsIndicatorOffsetX = positions.commsX;
        m_commsIndicatorOffsetY = positions.commsY;
        m_roadIncidentPanelOffsetX = positions.roadIncidentsX;
        m_roadIncidentPanelOffsetY = positions.roadIncidentsY;
        m_allIncidents.SetPosition(positions.allIncidentsX, positions.allIncidentsY);
        m_allIncidents.RestoreLayout(positions.allIncidents);
        m_roadDepictions.SetPosition(positions.roadDepictionsX, positions.roadDepictionsY);
        m_notificationHistoryOffsetX = positions.notificationHistoryX;
        m_notificationHistoryOffsetY = positions.notificationHistoryY;
        m_roadIncidentPanelCollapsed = positions.roadIncidentsCollapsed;
        m_roadIncidentPanelOpenProgress = m_showRoadIncidentPanel && !m_roadIncidentPanelCollapsed ? 1.0f : 0.0f;
        m_notificationHistoryCollapsed = positions.notificationHistoryCollapsed;
        m_usersPanelCollapsed = positions.usersCollapsed;
        m_responderChatCollapsed = positions.responderChatCollapsed;
        m_notificationHistoryOpenProgress =
            m_showNotificationHistory && !m_notificationHistoryCollapsed ? 1.0f : 0.0f;
        m_usersPanelOpenProgress = m_showUsersPanel && !m_usersPanelCollapsed ? 1.0f : 0.0f;
        m_responderChatOpenProgress = m_responderChatCollapsed ? 0.0f : 1.0f;

        // Restored state must supersede visibility animations started during setup.
        m_notificationHistoryTransition.Stop();
        m_usersPanelTransition.Stop();
        m_responderChatTransition.Stop();
        Invalidate();
    }

    MapOverlayPositions OverlayPositions() const
    {
        MapOverlayPositions positions;
        positions.mapControlsX = m_toolbarPanelOffsetX;
        positions.mapControlsY = m_toolbarPanelOffsetY;
        positions.countdownX = m_countdownPanelOffsetX;
        positions.countdownY = m_countdownPanelOffsetY;
        positions.usersX = m_usersPanelOffsetX;
        positions.usersY = m_usersPanelOffsetY;
        positions.privateChatX = m_privateChatOffsetX;
        positions.privateChatY = m_privateChatOffsetY;
        positions.responderChatX = m_responderChatOffsetX;
        positions.responderChatY = m_responderChatOffsetY;
        positions.fpsX = m_fpsCounterOffsetX;
        positions.fpsY = m_fpsCounterOffsetY;
        positions.commsX = m_commsIndicatorOffsetX;
        positions.commsY = m_commsIndicatorOffsetY;
        positions.roadIncidentsX = m_roadIncidentPanelOffsetX;
        positions.roadIncidentsY = m_roadIncidentPanelOffsetY;
        positions.allIncidentsX = m_allIncidents.OffsetX();
        positions.allIncidentsY = m_allIncidents.OffsetY();
        positions.allIncidents = m_allIncidents.SavedLayout();
        positions.roadDepictionsX = m_roadDepictions.OffsetX();
        positions.roadDepictionsY = m_roadDepictions.OffsetY();
        positions.notificationHistoryX = m_notificationHistoryOffsetX;
        positions.notificationHistoryY = m_notificationHistoryOffsetY;
        positions.roadIncidentsCollapsed = m_roadIncidentPanelCollapsed;
        positions.notificationHistoryCollapsed = m_notificationHistoryCollapsed;
        positions.usersCollapsed = m_usersPanelCollapsed;
        positions.responderChatCollapsed = m_responderChatCollapsed;
        return positions;
    }

    void NotifyOverlayPositionsChanged() const
    {
        if (m_onOverlayPositionsChanged)
            m_onOverlayPositionsChanged(OverlayPositions());
    }

    void SetCountdownPresets(const std::array<std::wstring, 3>& presets)
    {
        for (size_t i = 0; i < m_countdownPresets.size(); ++i) {
            ULONGLONG value = 0;
            if (TryParseCountdownText(presets[i], value))
                m_countdownPresets[i] = FormatCountdown(value);
        }
        Invalidate();
    }

    void SetNotificationAvoidanceEnabled(bool enabled)
    {
        if (m_avoidOverlaysForNotifications == enabled)
            return;

        m_avoidOverlaysForNotifications = enabled;
        Invalidate();
    }

    void SetActiveNotification(const AppNotification& notification)
    {
        m_activeNotification = notification;
        m_hasActiveNotification = !notification.title.empty() || !notification.body.empty();
        m_activeNotificationClosing = false;
        if (m_hasActiveNotification) {
            m_activeNotificationProgress = 0.0f;
            StartActiveNotificationAnimation(1.0f);
        }
        Invalidate();
    }

    void ClearActiveNotification()
    {
        if (!m_hasActiveNotification)
            return;

        m_activeNotificationClosing = true;
        StartActiveNotificationAnimation(0.0f);
        Invalidate();
    }

    void SetNotificationHistory(const std::vector<AppNotification>& notifications)
    {
        m_notificationHistory = notifications;
        if (m_notificationContextMenuIndex >= m_notificationHistory.size()) {
            m_notificationContextMenuVisible = false;
            m_notificationContextMenuIndex = static_cast<size_t>(-1);
        }
        m_notificationHistoryScroll = ClampNotificationHistoryScroll(m_notificationHistoryScroll);
        Invalidate();
    }

    void SetNotificationHistoryVisible(bool visible)
    {
        if (m_showNotificationHistory == visible)
            return;

        m_showNotificationHistory = visible;
        if (visible)
            m_notificationHistoryCollapsed = false;
        StartNotificationHistoryAnimation(visible ? 1.0f : 0.0f);
        m_notificationHistoryScroll = ClampNotificationHistoryScroll(m_notificationHistoryScroll);
        Invalidate();
    }

    void SetSelectedId(const std::wstring& id)
    {
        if (id != m_selectedId) {
            m_selectedWeatherWarningAnchor.reset();
            m_hoveredWeatherForecast.reset();
        }
        m_selectedId = id;
        Invalidate();
    }

    void EnsureOverlayAnimationTimer()
    {
        if (m_hwnd)
            SetTimer(m_hwnd, kOverlayAnimationTimer, 16, nullptr);
    }

    void StartOverlayTransition(map_overlay_animation::Transition& transition, float current, float target)
    {
        transition.Start(current, target, GetTickCount64());
        EnsureOverlayAnimationTimer();
    }

    void StartNotificationHistoryAnimation(float target)
    {
        StartOverlayTransition(m_notificationHistoryTransition, m_notificationHistoryOpenProgress, target);
    }

    void StartActiveNotificationAnimation(float target)
    {
        StartOverlayTransition(m_activeNotificationTransition, m_activeNotificationProgress, target);
    }

    void StartResponderChatAnimation(float target)
    {
        StartOverlayTransition(m_responderChatTransition, m_responderChatOpenProgress, target);
    }

    void StartUsersPanelAnimation(float target)
    {
        StartOverlayTransition(m_usersPanelTransition, m_usersPanelOpenProgress, target);
    }

    void StartRoadIncidentPanelAnimation(float target)
    {
        StartOverlayTransition(m_roadIncidentPanelTransition, m_roadIncidentPanelOpenProgress, target);
    }

    void UpdateOverlayAnimations()
    {
        const auto now = GetTickCount64();
        const bool notificationMoving = m_activeNotificationTransition.Advance(m_activeNotificationProgress, now, kOverlayAnimationMs);
        if (!notificationMoving && m_activeNotificationClosing && m_activeNotificationProgress <= 0.0f) {
            m_hasActiveNotification = false;
            m_activeNotificationClosing = false;
            m_activeNotification = {};
        }

        bool anyRunning = notificationMoving;
        const auto advance = [&](map_overlay_animation::Transition& transition, float& progress) {
            anyRunning |= transition.Advance(progress, now, kOverlayAnimationMs);
        };
        advance(m_notificationHistoryTransition, m_notificationHistoryOpenProgress);
        advance(m_responderChatTransition, m_responderChatOpenProgress);
        advance(m_usersPanelTransition, m_usersPanelOpenProgress);
        advance(m_roadIncidentPanelTransition, m_roadIncidentPanelOpenProgress);
        anyRunning |= m_showCountdownPanel && m_countdownAttention.Active(now);
        if (!anyRunning)
            KillTimer(m_hwnd, kOverlayAnimationTimer);

        Invalidate();
    }

    void CenterOnAlert(const std::wstring& id, bool besideAllIncidents = false)
    {
        for (size_t i = 0; i < m_alerts.size(); ++i) {
            if (m_alerts[i].id == id && m_alerts[i].hasLocation) {
                m_centerLat = m_alerts[i].latitude;
                m_centerLon = m_alerts[i].longitude;
                m_zoom = kAlertFocusZoom;
                if (besideAllIncidents)
                    PlaceMapCenterBesideAllIncidents();
                NormalizeCenter();
                Invalidate();
                return;
            }
        }
    }

    void FitToPoints(const std::vector<GeoPoint>& points, int singlePointZoom = 8, bool besideAllIncidents = false)
    {
        std::vector<GeoPoint> pts;
        pts.reserve(points.size());
        for (const GeoPoint& pt : points) {
            if (std::isfinite(pt.lat) && std::isfinite(pt.lon))
                pts.push_back(pt);
        }

        if (pts.empty()) {
            return;
        }

        if (pts.size() == 1) {
            m_centerLat = pts[0].lat;
            m_centerLon = pts[0].lon;
            m_zoom = ClampValue(singlePointZoom, kMinZoom, kMaxZoom);
            if (besideAllIncidents)
                PlaceMapCenterBesideAllIncidents();
            NormalizeCenter();
            Invalidate();
            return;
        }

        const ViewState view = BuildViewState();
        const auto focus = besideAllIncidents
            ? AllIncidentsMapFocusRect(view)
            : D2D1::RectF(0.0f, 0.0f, static_cast<float>(view.width), static_cast<float>(view.height));
        const double width = focus.right - focus.left;
        const double height = focus.bottom - focus.top;
        const double dx = (view.width - focus.left - focus.right) * 0.5;
        const double dy = (view.height - focus.top - focus.bottom) * 0.5;

        double minLat = pts[0].lat;
        double maxLat = pts[0].lat;
        double minLon = pts[0].lon;
        double maxLon = pts[0].lon;

        for (size_t i = 1; i < pts.size(); ++i) {
            minLat = MinValue(minLat, pts[i].lat);
            maxLat = MaxValue(maxLat, pts[i].lat);
            minLon = MinValue(minLon, pts[i].lon);
            maxLon = MaxValue(maxLon, pts[i].lon);
        }

        for (int z = kMaxZoom; z >= kMinZoom; --z) {
            WorldPoint a = GeoToWorld(maxLat, minLon, z);
            WorldPoint b = GeoToWorld(minLat, maxLon, z);

            double spanX = std::abs(b.x - a.x);
            double spanY = std::abs(b.y - a.y);

            if (spanX <= width * 0.85 && spanY <= height * 0.85) {
                m_zoom = z;
                WorldPoint centerWorld;
                centerWorld.x = (a.x + b.x) * 0.5 + dx;
                centerWorld.y = (a.y + b.y) * 0.5 + dy;

                GeoPoint centerGeo = WorldToGeo(centerWorld.x, centerWorld.y, z);
                m_centerLat = centerGeo.lat;
                m_centerLon = centerGeo.lon;
                NormalizeCenter();
                Invalidate();
                return;
            }
        }

        m_centerLat = (minLat + maxLat) * 0.5;
        m_centerLon = (minLon + maxLon) * 0.5;
        m_zoom = kDefaultZoom;
        if (besideAllIncidents)
            PlaceMapCenterBesideAllIncidents();
        NormalizeCenter();
        Invalidate();
    }

    void ResetView()
    {
        if (m_displayWorldMap) {
            m_centerLat = 0.0;
            m_centerLon = 0.0;
            m_zoom = kMinZoom;
        }
        else {
            m_centerLat = kDefaultCenterLat;
            m_centerLon = kDefaultCenterLon;
            m_zoom = kDefaultZoom;
        }
        NormalizeCenter();
        Invalidate();
    }

    void SetIrelandVisible(bool visible)
    {
        if (m_showIreland == visible)
            return;

        m_showIreland = visible;
        InvalidateSceneCache();
        Invalidate();
    }

    void FitToAlerts()
    {
        std::vector<GeoPoint> pts;
        for (const TrafficAlert& alert : m_alerts) {
            if (alert.hasLocation)
                pts.push_back({ alert.latitude, alert.longitude });
        }

        if (m_displayWorldMap) {
            for (const EarthquakeEvent& event : m_earthquakes) {
                if (event.hasLocation)
                    pts.push_back({ event.latitude, event.longitude });
            }

            for (const WeatherSystemEvent& system : m_weatherSystems) {
                if (system.hasLocation)
                    pts.push_back({ system.latitude, system.longitude });
                for (const WeatherForecastPoint& point : system.forecastTrack) {
                    if (point.hasLocation)
                        pts.push_back({ point.latitude, point.longitude });
                }
            }

            for (const WeatherWarningEvent& warning : m_weatherWarnings) {
                if (warning.hasLocation)
                    pts.push_back({ warning.latitude, warning.longitude });
                if (m_showWeatherWarningPolygons) {
                    for (const auto& polygon : warning.polygons)
                        pts.insert(pts.end(), polygon.exterior.begin(), polygon.exterior.end());
                }
            }

            for (const FloodEvent& flood : m_floods) {
                if (flood.hasLocation)
                    pts.push_back({ flood.latitude, flood.longitude });
            }
        }

        if (pts.empty()) {
            ResetView();
            return;
        }

        FitToPoints(pts, m_displayWorldMap ? 5 : 12);
    }

    static bool SameGeoPoint(const GeoPoint& a, const GeoPoint& b)
    {
        return std::abs(a.lat - b.lat) < 1e-10 && std::abs(a.lon - b.lon) < 1e-10;
    }

    static void RebuildBoundarySegments(const std::vector<GeoPoint>& points, std::vector<BoundarySegment>& segments)
    {
        segments.clear();
        if (points.size() < 2)
            return;

        segments.reserve(points.size());
        for (size_t i = 0; i < points.size(); ++i) {
            BoundarySegment segment;
            segment.a = points[i];
            segment.b = points[(i + 1) % points.size()];
            if (SameGeoPoint(segment.a, segment.b))
                continue;
            segment.minLat = MinValue(segment.a.lat, segment.b.lat);
            segment.maxLat = MaxValue(segment.a.lat, segment.b.lat);
            segment.minLon = MinValue(segment.a.lon, segment.b.lon);
            segment.maxLon = MaxValue(segment.a.lon, segment.b.lon);
            segments.push_back(segment);
        }

        std::sort(segments.begin(), segments.end(), [](const auto& a, const auto& b) {
            return a.minLat < b.minLat;
            });
    }

    static void SetBoundaryBounds(const std::vector<GeoPoint>& points, double& minLat, double& maxLat, double& minLon, double& maxLon)
    {
        if (points.empty()) {
            minLat = maxLat = minLon = maxLon = 0.0;
            return;
        }

        minLat = maxLat = points.front().lat;
        minLon = maxLon = points.front().lon;
        for (const GeoPoint& pt : points) {
            minLat = MinValue(minLat, pt.lat);
            maxLat = MaxValue(maxLat, pt.lat);
            minLon = MinValue(minLon, pt.lon);
            maxLon = MaxValue(maxLon, pt.lon);
        }
    }

    static std::vector<GeoPoint> SimplifyBoundaryRingPoints(const std::vector<GeoPoint>& source, double toleranceDegrees)
    {
        if (source.size() < 18 || toleranceDegrees <= 0.0)
            return source;

        std::vector<GeoPoint> input = source;
        if (input.size() > 1 && SameGeoPoint(input.front(), input.back()))
            input.pop_back();
        if (input.size() < 18)
            return source;

        const double toleranceSq = toleranceDegrees * toleranceDegrees;
        std::vector<GeoPoint> simplified;
        simplified.reserve(input.size());
        simplified.push_back(input.front());

        GeoPoint lastKept = input.front();
        for (size_t i = 1; i + 1 < input.size(); ++i) {
            const GeoPoint& pt = input[i];
            const double dLat = pt.lat - lastKept.lat;
            const double dLon = pt.lon - lastKept.lon;
            if (dLat * dLat + dLon * dLon >= toleranceSq) {
                simplified.push_back(pt);
                lastKept = pt;
            }
        }

        simplified.push_back(input.back());
        if (simplified.size() < 4)
            return source;
        return simplified;
    }

    static BoundaryLod BuildBoundaryLod(const BoundaryRing& source, double toleranceDegrees)
    {
        BoundaryLod lod;
        lod.points = SimplifyBoundaryRingPoints(source.points, toleranceDegrees);
        SetBoundaryBounds(lod.points, lod.minLat, lod.maxLat, lod.minLon, lod.maxLon);
        RebuildBoundarySegments(lod.points, lod.segmentsByMinLat);
        return lod;
    }

    static bool IsRepublicOfIrelandFeature(const json& feature)
    {
        if (!feature.is_object())
            return false;

        auto properties = feature.find("properties");
        if (properties == feature.end() || !properties->is_object())
            return false;

        auto isIrl = [&](const char* key) {
            auto value = properties->find(key);
            return value != properties->end() && value->is_string() &&
                ToLower(Utf8ToWide(value->get<std::string>())) == L"irl";
            };
        return isIrl("shapeISO") || isIrl("shapeGroup");
    }

    bool LoadBoundaryRingsFromFile(
        const std::filesystem::path& path,
        std::vector<BoundaryRing>& target,
        std::wstring* errorOut = nullptr,
        bool buildWorldLods = false)
    {
        std::ifstream in(path, std::ios::binary);
        if (!in) {
            if (errorOut)
                *errorOut = L"Could not open boundary file: " + path.wstring();
            return false;
        }

        json root;
        try {
            in >> root;
        }
        catch (const std::exception& e) {
            if (errorOut)
                *errorOut = L"Boundary JSON parse failed: " + Utf8ToWide(e.what());
            return false;
        }

        struct TaggedBoundaryRing
        {
            std::vector<GeoPoint> points;
            bool republicOfIreland = false;
        };

        std::vector<TaggedBoundaryRing> rings;
        if (!buildWorldLods && root.is_object() &&
            root.value("type", "") == "FeatureCollection" &&
            root.contains("features") && root["features"].is_array())
        {
            for (const auto& feature : root["features"]) {
                std::vector<std::vector<GeoPoint>> featureRings;
                CollectBoundaryRingsFromNode(feature, featureRings);
                const bool republicOfIreland = IsRepublicOfIrelandFeature(feature);
                for (auto& ring : featureRings)
                    rings.push_back({ std::move(ring), republicOfIreland });
            }
        }
        else {
            std::vector<std::vector<GeoPoint>> untaggedRings;
            CollectBoundaryRingsFromNode(root, untaggedRings);
            for (auto& ring : untaggedRings)
                rings.push_back({ std::move(ring), false });
        }

        if (rings.empty()) {
            if (errorOut)
                *errorOut = L"No boundary rings found in GeoJSON file.";
            return false;
        }

        target.clear();
        target.reserve(rings.size());
        for (auto& taggedRing : rings) {
            if (taggedRing.points.empty())
                continue;

            BoundaryRing cached;
            cached.points = std::move(taggedRing.points);
            SetBoundaryBounds(cached.points, cached.minLat, cached.maxLat, cached.minLon, cached.maxLon);
            cached.ireland = taggedRing.republicOfIreland;
            if (cached.ireland) {
                cached.points = SimplifyBoundaryRingPoints(cached.points, 0.030);
                SetBoundaryBounds(cached.points, cached.minLat, cached.maxLat, cached.minLon, cached.maxLon);
            }
            RebuildBoundarySegments(cached.points, cached.segmentsByMinLat);
            if (buildWorldLods) {
                cached.worldLods.reserve(4);
                cached.worldLods.push_back(BuildBoundaryLod(cached, kWorldLodDetailToleranceDegrees));
                cached.worldLods.push_back(BuildBoundaryLod(cached, kWorldLodMidToleranceDegrees));
                cached.worldLods.push_back(BuildBoundaryLod(cached, kWorldLodFarToleranceDegrees));
                cached.worldLods.push_back(BuildBoundaryLod(cached, kWorldLodGlobalToleranceDegrees));
                for (auto& lod : cached.worldLods)
                    EnsureBoundaryFillGeometry(lod);
            }
            target.push_back(std::move(cached));
        }

        InvalidateSceneCache();
        Invalidate();
        return true;
    }

    bool LoadUkBoundaryFromFile(const std::filesystem::path& path, std::wstring* errorOut = nullptr)
    {
        return LoadBoundaryRingsFromFile(path, m_ukBoundaryRings, errorOut, false);
    }

    bool LoadWorldBoundaryFromFile(const std::filesystem::path& path, std::wstring* errorOut = nullptr)
    {
        return LoadBoundaryRingsFromFile(path, m_worldBoundaryRings, errorOut, true);
    }

private:
    static bool NotesEqual(const std::vector<MapNote>& a, const std::vector<MapNote>& b)
    {
        if (a.size() != b.size())
            return false;

        for (size_t i = 0; i < a.size(); ++i) {
            if (a[i].id != b[i].id ||
                a[i].author != b[i].author ||
                a[i].text != b[i].text ||
                a[i].timestamp != b[i].timestamp ||
                std::abs(a[i].latitude - b[i].latitude) > 1e-9 ||
                std::abs(a[i].longitude - b[i].longitude) > 1e-9)
            {
                return false;
            }
        }

        return true;
    }

    static bool RegisterClass()
    {
        static bool registered = false;
        if (registered)
            return true;

        WNDCLASSEXW wc{};
        wc.cbSize = sizeof(wc);
        wc.style = CS_HREDRAW | CS_VREDRAW | CS_DBLCLKS;
        wc.lpfnWndProc = MapWndProc;
        wc.hInstance = GetModuleHandleW(nullptr);
        wc.lpszClassName = kMapClassName;
        wc.hCursor = LoadCursorW(nullptr, IDC_ARROW);
        wc.hbrBackground = static_cast<HBRUSH>(GetStockObject(NULL_BRUSH));

        if (!RegisterClassExW(&wc) && GetLastError() != ERROR_CLASS_ALREADY_EXISTS)
            return false;

        registered = true;
        return true;
    }

    static LRESULT CALLBACK MapWndProc(HWND hwnd, UINT msg, WPARAM wParam, LPARAM lParam)
    {
        Impl* self = nullptr;

        if (msg == WM_NCCREATE) {
            CREATESTRUCTW* cs = reinterpret_cast<CREATESTRUCTW*>(lParam);
            self = reinterpret_cast<Impl*>(cs->lpCreateParams);
            SetWindowLongPtrW(hwnd, GWLP_USERDATA, reinterpret_cast<LONG_PTR>(self));
            self->m_hwnd = hwnd;
        }
        else {
            self = reinterpret_cast<Impl*>(GetWindowLongPtrW(hwnd, GWLP_USERDATA));
        }

        if (self)
            return self->HandleMessage(msg, wParam, lParam);

        return DefWindowProcW(hwnd, msg, wParam, lParam);
    }

    LRESULT HandleMessage(UINT msg, WPARAM wParam, LPARAM lParam)
    {
        switch (msg) {
        case WM_CREATE:
            return 0;

        case WM_SIZE:
            if (m_hwndRt) {
                UINT w = static_cast<UINT>(std::max<LONG>(1L, LOWORD(lParam)));
                UINT h = static_cast<UINT>(std::max<LONG>(1L, HIWORD(lParam)));
                m_hwndRt->Resize(D2D1::SizeU(w, h));
                InvalidateSceneCache();
            }
            ClampToolbarPanelOffsets(BuildViewState());
            ClampUsersPanelOffsets(BuildViewState());
            ClampPrivateChatPanelOffsets(BuildViewState());
            ClampCountdownPanelOffsets(BuildViewState());
            ClampResponderChatPanelOffsets(BuildViewState());
            ClampFpsCounterOffsets(BuildViewState());
            ClampCommsIndicatorOffsets(BuildViewState());
            ClampRoadIncidentPanelOffsets(BuildViewState());
            return 0;

        case WM_PAINT:
            OnPaint();
            return 0;

        case WM_TIMER:
            if (wParam == kRadarRefreshTimer) {
                RequestRadarCatalog();
                Invalidate();
                return 0;
            }
            if (wParam == kInteractionIdleTimer) {
                KillTimer(m_hwnd, kInteractionIdleTimer);
                m_interactivePan = false;
                m_wheelZoomActive = false;
                Invalidate();
                return 0;
            }
            if (wParam == kOverlayAnimationTimer) {
                UpdateOverlayAnimations();
                return 0;
            }
            if (wParam == kSceneCacheRefreshTimer) {
                KillTimer(m_hwnd, kSceneCacheRefreshTimer);
                m_sceneCacheRefreshPending = false;

                const ULONGLONG now = GetTickCount64();
                if (m_sceneCacheDirty && m_sceneCacheAllowDirtyUntilMs > now) {
                    const UINT delay = static_cast<UINT>(ClampValue<ULONGLONG>(m_sceneCacheAllowDirtyUntilMs - now, 16, kSceneCacheRefreshMs));
                    SetTimer(m_hwnd, kSceneCacheRefreshTimer, delay, nullptr);
                    m_sceneCacheRefreshPending = true;
                    return 0;
                }

                if (m_sceneCacheDirty && (m_interactivePan || IsOverlayUiDragActive())) {
                    m_sceneCacheAllowDirtyUntilMs = now + kSceneCacheRefreshMs;
                    SetTimer(m_hwnd, kSceneCacheRefreshTimer, kSceneCacheRefreshMs, nullptr);
                    m_sceneCacheRefreshPending = true;
                    return 0;
                }

                if (m_sceneCacheDirty &&
                    m_sceneBitmap &&
                    m_sceneCacheLastRebuildMs != 0 &&
                    now < m_sceneCacheLastRebuildMs + kSceneCacheMinRebuildIntervalMs)
                {
                    const ULONGLONG due = m_sceneCacheLastRebuildMs + kSceneCacheMinRebuildIntervalMs;
                    const UINT delay = static_cast<UINT>(ClampValue<ULONGLONG>(due - now, 16, kSceneCacheMinRebuildIntervalMs));
                    m_sceneCacheAllowDirtyUntilMs = due;
                    SetTimer(m_hwnd, kSceneCacheRefreshTimer, delay, nullptr);
                    m_sceneCacheRefreshPending = true;
                    return 0;
                }

                m_sceneCacheAllowDirtyUntilMs = 0;
                InvalidateRect(m_hwnd, nullptr, FALSE);
                return 0;
            }
            if (wParam == kCountdownTimer) {
                UpdateCountdown();
                return 0;
            }
            if (wParam == kPrivateUnreadPulseTimer) {
                if (m_privateMessageUnreadCounts.empty() ||
                    GetTickCount64() >= m_privateUnreadPulseUntilMs)
                {
                    m_privateUnreadPulseUntilMs = 0;
                    KillTimer(m_hwnd, kPrivateUnreadPulseTimer);
                }
                Invalidate();
                return 0;
            }
            if (wParam == kCommsIndicatorPulseTimer) {
                if (!m_showCommsIndicator || m_privateMessageUnreadCounts.empty())
                    KillTimer(m_hwnd, kCommsIndicatorPulseTimer);
                Invalidate();
                return 0;
            }
            break;

        case WM_ERASEBKGND:
            return 1;

        case WM_LBUTTONDOWN:
            SetFocus(m_hwnd);
            m_hoverPoint = POINT{ GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam) };
            m_leftButtonDown = true;
            if (HandleOverlayContextMenuPointerDown(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam)))
                return 0;
            EnsureDeviceResources();
            {
                const int x = GET_X_LPARAM(lParam);
                const int y = GET_Y_LPARAM(lParam);
                const OverlayPanelKind panel = TopOverlayPanelAt(x, y);
                if (panel != OverlayPanelKind::None) {
                    if (m_overlayInputFocus == OverlayInputFocus::RoadDepictions &&
                        panel != OverlayPanelKind::RoadDepictions)
                        ClearOverlayInputFocus();
                    BringOverlayPanelToFront(panel);
                    if (!HandleOverlayPanelPointerDown(panel, x, y)) {
                        SetCapture(m_hwnd);
                        m_notificationUiMouseDown = true;
                    }
                    return 0;
                }
            }
            if (m_rt && HandleNotePointerDown(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam)))
                return 0;
            if (HandlePolygonPointPointerDown(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam)))
                return 0;
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_notificationUiMouseDown = false;
            m_mouseDown.x = GET_X_LPARAM(lParam);
            m_mouseDown.y = GET_Y_LPARAM(lParam);
            m_lastMouse = m_mouseDown;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            return 0;

        case WM_MOUSEMOVE:
            OnMouseMove(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam), static_cast<UINT>(wParam));
            return 0;

        case WM_MOUSELEAVE:
            m_trackingMouseLeave = false;
            if (HitRoadDepictionsInterface(m_hoverPoint.x, m_hoverPoint.y))
                Invalidate();
            m_hoverPoint = POINT{ -10000, -10000 };
            m_leftButtonDown = false;
            if (!m_hoveredAlertId.empty() || !m_hoveredEarthquakeId.empty() || !m_hoveredWeatherSystemId.empty() ||
                m_hoveredWeatherForecast ||
                !m_hoveredWeatherWarning.id.empty() || !m_hoveredFloodId.empty()) {
                m_hoveredAlertId.clear();
                m_hoveredEarthquakeId.clear();
                m_hoveredWeatherSystemId.clear();
                m_hoveredWeatherForecast.reset();
                m_hoveredWeatherWarning = {};
                m_hoveredFloodId.clear();
                Invalidate();
            }
            return 0;

        case WM_LBUTTONUP:
            m_hoverPoint = POINT{ GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam) };
            m_leftButtonDown = false;
            OnLeftButtonUp(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam));
            return 0;

        case WM_CAPTURECHANGED:
            if (m_allIncidentsPointerDown)
                FinishAllIncidentsPointer();
            if (m_roadDepictionsPointerDown)
                FinishRoadDepictionsPointer();
            break;

        case WM_SETFOCUS:
        case WM_KILLFOCUS:
            if (m_roadDepictions.Visible())
                Invalidate();
            break;

        case WM_RBUTTONDOWN: {
            const int x = GET_X_LPARAM(lParam);
            const int y = GET_Y_LPARAM(lParam);
            if (HitOverlayContextMenu(x, y))
                return 0;
            HideOverlayContextMenus();
            const OverlayPanelKind panel = TopOverlayPanelAt(x, y);
            if (panel != OverlayPanelKind::None) {
                BringOverlayPanelToFront(panel);
                switch (panel) {
                case OverlayPanelKind::RoadIncidents: HandleRoadIncidentPanelRightClick(x, y); break;
                case OverlayPanelKind::AllIncidents: HandleAllIncidentsRightClick(x, y); break;
                case OverlayPanelKind::Countdown: HandleCountdownRightClick(x, y); break;
                case OverlayPanelKind::MapControls: HandleMapControlsRightClick(x, y); break;
                case OverlayPanelKind::Users: HandleUserContextRightClick(x, y); break;
                case OverlayPanelKind::ResponderChat: HandleChatContextRightClick(x, y); break;
                case OverlayPanelKind::Notification: HandleNotificationHistoryRightClick(x, y); break;
                default: break;
                }
            }
            else {
                HandleMapRightClick(x, y);
            }
            return 0;
        }

        case WM_LBUTTONDBLCLK:
            OnDoubleClick(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam));
            return 0;

        case WM_MOUSEWHEEL:
            OnMouseWheel(GET_X_LPARAM(lParam), GET_Y_LPARAM(lParam), GET_WHEEL_DELTA_WPARAM(wParam));
            return 0;

        case WM_KEYDOWN:
            if (wParam == VK_ESCAPE) {
                // One action per press: closing a popup or leaving an editor must not also deselect.
                if ((lParam & (1L << 30)) != 0 || HideOverlayContextMenus())
                    return 0;
                if (!m_polygonCaptureActive &&
                    (m_overlayInputFocus == OverlayInputFocus::None || m_overlayInputFocus == OverlayInputFocus::AllIncidents) &&
                    m_onIncidentDeselect && m_onIncidentDeselect())
                {
                    return 0;
                }
            }
            if (m_overlayInputFocus == OverlayInputFocus::Countdown) {
                if (HandleCountdownKeyDown(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::PrivateChat) {
                if (HandlePrivateChatKeyDown(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::ResponderChat) {
                if (HandleResponderChatKeyDown(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::NoteEditor) {
                if (HandleNoteEditorKeyDown(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::RoadSearch) {
                if (HandleRoadIncidentSearchKeyDown(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::AllIncidents) {
                const auto view = BuildViewState();
                if (HandleAllIncidentsRequest(m_allIncidents.KeyDown(view.width, view.height, wParam)))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::RoadDepictions) {
                HandleRoadDepictionsKeyDown(wParam, (lParam & (1L << 30)) != 0);
                return 0;
            }
            break;

        case WM_CHAR:
            if (m_overlayInputFocus == OverlayInputFocus::Countdown) {
                if (HandleCountdownChar(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::PrivateChat) {
                if (HandlePrivateChatChar(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::ResponderChat) {
                if (HandleResponderChatChar(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::NoteEditor) {
                if (HandleNoteEditorChar(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::RoadSearch) {
                if (HandleRoadIncidentSearchChar(wParam))
                    return 0;
            }
            else if (m_overlayInputFocus == OverlayInputFocus::RoadDepictions) {
                RECT client{};
                GetClientRect(m_hwnd, &client);
                if (wParam >= 32 && wParam != 127 && m_roadDepictions.InputFocused(client.right, client.bottom)) {
                    const auto ch = static_cast<wchar_t>(wParam);
                    if (m_roadDepictions.InsertText(std::wstring_view(&ch, 1)))
                        Invalidate();
                }
                return 0;
            }
            break;

        case WM_APP_TILE_READY:
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return 0;

        case WM_APP_SCENE_CACHE_READY:
            AdoptAsyncSceneCacheResult(std::unique_ptr<SceneCacheBuildResult>(reinterpret_cast<SceneCacheBuildResult*>(lParam)));
            return 0;

        case WM_APP_SCENE_TILE_READY:
            AdoptSceneTileResult(std::unique_ptr<SceneTileBuildResult>(reinterpret_cast<SceneTileBuildResult*>(lParam)));
            return 0;

        case WM_APP_WEATHER_WARNING_TILE_READY:
            AdoptWeatherWarningTileResult(std::unique_ptr<WeatherWarningTileBuildResult>(reinterpret_cast<WeatherWarningTileBuildResult*>(lParam)));
            return 0;

        case WM_APP_RADAR_CATALOG_READY:
            AdoptRadarCatalog();
            return 0;

        case WM_DESTROY:
            KillTimer(m_hwnd, kRadarRefreshTimer);
            m_radarCatalogRequest.reset();
            ClearTileCache();
            DiscardDeviceResources();
            return 0;
        }

        return DefWindowProcW(m_hwnd, msg, wParam, lParam);
    }

    static WorldPoint GeoToWorld(double lat, double lon, int zoom)
    {
        lat = ClampValue(lat, -kMaxMercatorLat, kMaxMercatorLat);

        double worldSize = 256.0 * static_cast<double>(1 << zoom);
        double x = (lon + 180.0) / 360.0 * worldSize;
        double sinLat = std::sin(lat * kPi / 180.0);
        double y = (0.5 - std::log((1.0 + sinLat) / (1.0 - sinLat)) / (4.0 * kPi)) * worldSize;

        return { x, y };
    }

    static double WorldPixelSizeForZoom(int zoom)
    {
        return 256.0 * static_cast<double>(1 << zoom);
    }

    static int SceneTileCountForZoom(int zoom)
    {
        const double worldSize = WorldPixelSizeForZoom(zoom);
        return MaxValue(1, static_cast<int>(std::ceil(worldSize / static_cast<double>(kSceneTileSize))));
    }

    static int NormalizeSceneTileX(int x, int zoom)
    {
        const int count = SceneTileCountForZoom(zoom);
        if (count <= 1)
            return 0;
        int normalized = x % count;
        if (normalized < 0)
            normalized += count;
        return normalized;
    }

    static GeoPoint WorldToGeo(double x, double y, int zoom)
    {
        double worldSize = 256.0 * static_cast<double>(1 << zoom);
        double lon = x / worldSize * 360.0 - 180.0;

        double n = kPi - 2.0 * kPi * y / worldSize;
        double lat = 180.0 / kPi * std::atan(std::sinh(n));
        return { lat, lon };
    }

    GeoPoint ScreenToGeo(int sx, int sy) const
    {
        RECT rc{};
        GetClientRect(m_hwnd, &rc);

        LONG width = std::max<LONG>(1L, rc.right - rc.left);
        LONG height = std::max<LONG>(1L, rc.bottom - rc.top);

        WorldPoint center = GeoToWorld(m_centerLat, m_centerLon, m_zoom);
        double worldX = center.x + (sx - width * 0.5);
        double worldY = center.y + (sy - height * 0.5);

        return WorldToGeo(worldX, worldY, m_zoom);
    }

    struct ViewState
    {
        int width = 1;
        int height = 1;
        WorldPoint centerWorld{};
        double minLat = -kMaxMercatorLat;
        double maxLat = kMaxMercatorLat;
        double minLon = -180.0;
        double maxLon = 180.0;
        bool wrapsLongitude = false;
        bool allLongitudes = true;
    };

    struct SceneCacheRingSnapshot
    {
        std::vector<GeoPoint> points;
    };

    struct SceneCacheBuildRequest
    {
        uint64_t generation = 0;
        MapColourPalette colours = kClassicMapColours;
        int zoom = kDefaultZoom;
        int cacheWidth = 1;
        int cacheHeight = 1;
        int viewportWidth = 1;
        int viewportHeight = 1;
        bool displayWorldMap = false;
        bool includeRoadDepictions = false;
        WorldPoint centerWorld{};
        ViewState boundaryView{};
        std::vector<SceneCacheRingSnapshot> rings;
        std::shared_ptr<const std::vector<RoadDepictionRoute>> roadRoutes;
        std::unordered_set<std::wstring> hiddenRoadDepictionIds;
    };

    struct SceneCacheBuildResult
    {
        uint64_t generation = 0;
        int zoom = kDefaultZoom;
        int cacheWidth = 1;
        int cacheHeight = 1;
        int viewportWidth = 1;
        int viewportHeight = 1;
        bool displayWorldMap = false;
        WorldPoint centerWorld{};
        std::vector<BYTE> pixels;
        bool success = false;
    };

    struct SceneTileBuildRequest
    {
        SceneTileKey key{};
        uint64_t generation = 0;
        MapColourPalette colours = kClassicMapColours;
        int tileSize = kSceneTileSize;
        bool includeRoadDepictions = false;
        WorldPoint tileCenterWorld{};
        ViewState boundaryView{};
        std::vector<SceneCacheRingSnapshot> rings;
        std::shared_ptr<const std::vector<RoadDepictionRoute>> roadRoutes;
        std::unordered_set<std::wstring> hiddenRoadDepictionIds;
    };

    struct SceneTileBuildResult
    {
        SceneTileKey key{};
        uint64_t generation = 0;
        int tileSize = kSceneTileSize;
        std::vector<BYTE> pixels;
        bool success = false;
    };

    struct WeatherWarningTileBuildRequest
    {
        SceneTileKey key{};
        uint64_t generation = 0;
        int tileSize = kSceneTileSize;
        WorldPoint tileCenterWorld{};
        ViewState view{};
        std::shared_ptr<const std::vector<WeatherWarningTileSnapshot>> warnings;
    };

    struct WeatherWarningTileBuildResult
    {
        SceneTileKey key{};
        uint64_t generation = 0;
        int tileSize = kSceneTileSize;
        std::vector<BYTE> pixels;
        bool success = false;
    };

    struct SceneTileDrawItem
    {
        SceneTileKey key{};
        int drawTileX = 0;
        int drawTileY = 0;
        D2D1_RECT_F dest{};
    };

    static double NormalizeLongitude(double lon)
    {
        while (lon < -180.0) lon += 360.0;
        while (lon > 180.0) lon -= 360.0;
        return lon;
    }

    ViewState BuildViewState(double marginPixels = 0.0) const
    {
        RECT rc{};
        GetClientRect(m_hwnd, &rc);

        return BuildViewStateForSize(
            std::max(1, static_cast<int>(rc.right - rc.left)),
            std::max(1, static_cast<int>(rc.bottom - rc.top)),
            marginPixels);
    }

    ViewState BuildViewStateForSize(int width, int height, double marginPixels = 0.0) const
    {
        ViewState view;
        view.width = std::max(1, width);
        view.height = std::max(1, height);
        view.centerWorld = GeoToWorld(m_centerLat, m_centerLon, m_zoom);

        const double left = view.centerWorld.x - view.width * 0.5 - marginPixels;
        const double right = view.centerWorld.x + view.width * 0.5 + marginPixels;
        const double top = view.centerWorld.y - view.height * 0.5 - marginPixels;
        const double bottom = view.centerWorld.y + view.height * 0.5 + marginPixels;

        GeoPoint nw = WorldToGeo(left, top, m_zoom);
        GeoPoint se = WorldToGeo(right, bottom, m_zoom);

        view.minLat = ClampValue(MinValue(nw.lat, se.lat), -kMaxMercatorLat, kMaxMercatorLat);
        view.maxLat = ClampValue(MaxValue(nw.lat, se.lat), -kMaxMercatorLat, kMaxMercatorLat);

        // Longitude can wrap when the viewport crosses the antimeridian. Keep this
        // explicit so high-zoom culling remains cheap without hiding wrapped points.
        const double worldSize = 256.0 * static_cast<double>(1 << m_zoom);
        view.allLongitudes = (right - left) >= worldSize;
        view.minLon = NormalizeLongitude(nw.lon);
        view.maxLon = NormalizeLongitude(se.lon);
        view.wrapsLongitude = !view.allLongitudes && view.minLon > view.maxLon;

        return view;
    }

    static ViewState BuildViewStateFromCenter(
        int width,
        int height,
        int zoom,
        const WorldPoint& centerWorld,
        double marginPixels = 0.0)
    {
        ViewState view;
        view.width = std::max(1, width);
        view.height = std::max(1, height);
        view.centerWorld = centerWorld;

        const double left = view.centerWorld.x - view.width * 0.5 - marginPixels;
        const double right = view.centerWorld.x + view.width * 0.5 + marginPixels;
        const double top = view.centerWorld.y - view.height * 0.5 - marginPixels;
        const double bottom = view.centerWorld.y + view.height * 0.5 + marginPixels;

        GeoPoint nw = WorldToGeo(left, top, zoom);
        GeoPoint se = WorldToGeo(right, bottom, zoom);

        view.minLat = ClampValue(MinValue(nw.lat, se.lat), -kMaxMercatorLat, kMaxMercatorLat);
        view.maxLat = ClampValue(MaxValue(nw.lat, se.lat), -kMaxMercatorLat, kMaxMercatorLat);

        const double worldSize = WorldPixelSizeForZoom(zoom);
        view.allLongitudes = (right - left) >= worldSize;
        view.minLon = NormalizeLongitude(nw.lon);
        view.maxLon = NormalizeLongitude(se.lon);
        view.wrapsLongitude = !view.allLongitudes && view.minLon > view.maxLon;

        return view;
    }

    D2D1_POINT_2F GeoToScreen(const ViewState& view, double lat, double lon) const
    {
        WorldPoint p = GeoToWorld(lat, lon, m_zoom);
        const double worldSize = 256.0 * static_cast<double>(1 << m_zoom);
        while (p.x - view.centerWorld.x > worldSize * 0.5)
            p.x -= worldSize;
        while (p.x - view.centerWorld.x < -worldSize * 0.5)
            p.x += worldSize;

        float x = static_cast<float>((p.x - view.centerWorld.x) + view.width * 0.5);
        float y = static_cast<float>((p.y - view.centerWorld.y) + view.height * 0.5);

        return D2D1::Point2F(x, y);
    }

    static D2D1_POINT_2F GeoToScreenForZoom(const ViewState& view, double lat, double lon, int zoom)
    {
        WorldPoint p = GeoToWorld(lat, lon, zoom);
        const double worldSize = WorldPixelSizeForZoom(zoom);
        while (p.x - view.centerWorld.x > worldSize * 0.5)
            p.x -= worldSize;
        while (p.x - view.centerWorld.x < -worldSize * 0.5)
            p.x += worldSize;

        return D2D1::Point2F(
            static_cast<float>((p.x - view.centerWorld.x) + view.width * 0.5),
            static_cast<float>((p.y - view.centerWorld.y) + view.height * 0.5));
    }

    D2D1_POINT_2F GeoToScreen(double lat, double lon) const
    {
        return GeoToScreen(BuildViewState(), lat, lon);
    }

    static bool IsGeoPointInView(const ViewState& view, double lat, double lon)
    {
        if (!std::isfinite(lat) || !std::isfinite(lon))
            return false;

        if (lat < view.minLat || lat > view.maxLat)
            return false;

        if (view.allLongitudes)
            return true;

        lon = NormalizeLongitude(lon);

        if (view.wrapsLongitude)
            return lon >= view.minLon || lon <= view.maxLon;

        return lon >= view.minLon && lon <= view.maxLon;
    }

    static bool AnyPointInViewStatic(const ViewState& view, const std::vector<GeoPoint>& points)
    {
        for (const GeoPoint& pt : points) {
            if (IsGeoPointInView(view, pt.lat, pt.lon))
                return true;
        }
        return false;
    }

    static bool RoadRouteIntersectsView(const ViewState& view, const RoadDepictionRoute& route)
    {
        if (route.points.size() < 2)
            return false;
        if (route.maxLat < view.minLat || route.minLat > view.maxLat)
            return false;
        return AnyPointInViewStatic(view, route.points);
    }

    static size_t RoadDepictionDetailLevel(int zoom)
    {
        return zoom <= 7 ? 0 : zoom <= 10 ? 1 : zoom <= 13 ? 2 : 3;
    }

    static const std::vector<GeoPoint>& RoadRoutePointsForZoom(const RoadDepictionRoute& route, int zoom)
    {
        if (zoom <= 7 && route.farPoints.size() >= 2)
            return route.farPoints;
        if (zoom <= 10 && route.midPoints.size() >= 2)
            return route.midPoints;
        if (zoom <= 13 && route.nearPoints.size() >= 2)
            return route.nearPoints;
        return route.points;
    }

    static void RoadRouteBoundsForZoom(
        const RoadDepictionRoute& route,
        int zoom,
        double& minLat,
        double& maxLat,
        double& minLon,
        double& maxLon)
    {
        if (zoom <= 7 && route.farPoints.size() >= 2) {
            minLat = route.farMinLat;
            maxLat = route.farMaxLat;
            minLon = route.farMinLon;
            maxLon = route.farMaxLon;
            return;
        }
        if (zoom <= 10 && route.midPoints.size() >= 2) {
            minLat = route.midMinLat;
            maxLat = route.midMaxLat;
            minLon = route.midMinLon;
            maxLon = route.midMaxLon;
            return;
        }
        if (zoom <= 13 && route.nearPoints.size() >= 2) {
            minLat = route.nearMinLat;
            maxLat = route.nearMaxLat;
            minLon = route.nearMinLon;
            maxLon = route.nearMaxLon;
            return;
        }

        minLat = route.minLat;
        maxLat = route.maxLat;
        minLon = route.minLon;
        maxLon = route.maxLon;
    }

    static bool RoadBoundsIntersectView(const ViewState& view, double minLat, double maxLat, double minLon, double maxLon)
    {
        if (maxLat < view.minLat || minLat > view.maxLat)
            return false;
        return LongitudeRangesIntersect(view, minLon, maxLon);
    }

    static bool RoadRouteIntersectsView(const ViewState& view, const RoadDepictionRoute& route, int zoom)
    {
        double minLat = 0.0;
        double maxLat = 0.0;
        double minLon = 0.0;
        double maxLon = 0.0;
        RoadRouteBoundsForZoom(route, zoom, minLat, maxLat, minLon, maxLon);
        return RoadBoundsIntersectView(view, minLat, maxLat, minLon, maxLon);
    }

    static bool RoadSegmentIntersectsView(const ViewState& view, const GeoPoint& a, const GeoPoint& b)
    {
        const double minLat = MinValue(a.lat, b.lat);
        const double maxLat = MaxValue(a.lat, b.lat);
        const double minLon = MinValue(a.lon, b.lon);
        const double maxLon = MaxValue(a.lon, b.lon);
        return RoadBoundsIntersectView(view, minLat, maxLat, minLon, maxLon);
    }

    static bool RectsIntersect(const D2D1_RECT_F& a, const D2D1_RECT_F& b)
    {
        return a.left < b.right && a.right > b.left &&
            a.top < b.bottom && a.bottom > b.top;
    }

    static float RectIntersectionArea(const D2D1_RECT_F& a, const D2D1_RECT_F& b)
    {
        const float left = MaxValue(a.left, b.left);
        const float top = MaxValue(a.top, b.top);
        const float right = MinValue(a.right, b.right);
        const float bottom = MinValue(a.bottom, b.bottom);
        if (right <= left || bottom <= top)
            return 0.0f;
        return (right - left) * (bottom - top);
    }

    static float RectCenterDistanceSq(const D2D1_RECT_F& rect, float x, float y)
    {
        const float centerX = (rect.left + rect.right) * 0.5f;
        const float centerY = (rect.top + rect.bottom) * 0.5f;
        const float dx = centerX - x;
        const float dy = centerY - y;
        return dx * dx + dy * dy;
    }

    static int PositiveModulo(int value, int modulus)
    {
        int result = value % modulus;
        return result < 0 ? result + modulus : result;
    }

    void NormalizeCenter()
    {
        if (m_centerLon < -540.0 || m_centerLon > 540.0)
            m_centerLon = NormalizeLongitude(m_centerLon);
        m_centerLat = ClampValue(m_centerLat, -kMaxMercatorLat, kMaxMercatorLat);
        m_zoom = ClampValue(m_zoom, kMinZoom, kMaxZoom);
    }

    void Invalidate()
    {
        if (m_hwnd)
            InvalidateRect(m_hwnd, nullptr, FALSE);
    }

    void InvalidateSceneCache()
    {
        KillTimer(m_hwnd, kSceneCacheRefreshTimer);
        m_sceneBitmap.Reset();
        m_sceneBitmapBack.Reset();
        m_sceneCacheDirty = false;
        m_sceneCacheRefreshPending = false;
        m_sceneCacheAllowDirtyUntilMs = 0;
        m_sceneCacheLastRebuildMs = 0;
        m_sceneBitmapWidth = 0;
        m_sceneBitmapHeight = 0;
        m_sceneViewportWidth = 0;
        m_sceneViewportHeight = 0;
        ClearSceneTileCache();
    }

    void MarkSceneCacheDirtyDeferred(bool invalidateIfMissing = true)
    {
        m_sceneCacheDirty = true;
        m_sceneCacheAllowDirtyUntilMs = GetTickCount64() + kSceneCacheRefreshMs;
        if (!m_sceneCacheRefreshPending) {
            SetTimer(m_hwnd, kSceneCacheRefreshTimer, kSceneCacheRefreshMs, nullptr);
            m_sceneCacheRefreshPending = true;
        }

        if (invalidateIfMissing && !m_sceneBitmap)
            InvalidateRect(m_hwnd, nullptr, FALSE);
    }

    void MoveCenterByPixels(int dx, int dy)
    {
        WorldPoint center = GeoToWorld(m_centerLat, m_centerLon, m_zoom);
        center.x += dx;
        center.y += dy;

        GeoPoint geo = WorldToGeo(center.x, center.y, m_zoom);
        m_centerLat = geo.lat;
        m_centerLon = geo.lon;
        NormalizeCenter();
    }

    static float AlertMarkerOuterRadius(bool selected)
    {
        return selected ? 15.0f : 11.0f;
    }

    static ComPtr<ID2D1PathGeometry> CreateAlertPinTailGeometry(float outerRadius)
    {
        ComPtr<ID2D1PathGeometry> geometry;
        if (!g_d2dFactory || FAILED(g_d2dFactory->CreatePathGeometry(&geometry)))
            return nullptr;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geometry->Open(&sink)))
            return nullptr;

        const float headY = -outerRadius - 7.0f;
        sink->BeginFigure(
            D2D1::Point2F(-outerRadius * 0.58f, headY + outerRadius * 0.35f),
            D2D1_FIGURE_BEGIN_FILLED);
        sink->AddLine(D2D1::Point2F(0.0f, 0.0f));
        sink->AddLine(D2D1::Point2F(outerRadius * 0.58f, headY + outerRadius * 0.35f));
        sink->EndFigure(D2D1_FIGURE_END_CLOSED);
        if (FAILED(sink->Close()))
            return nullptr;
        return geometry;
    }

    static D2D1_POINT_2F AlertMarkerHeadCenter(
        const D2D1_POINT_2F& location, bool selected)
    {
        return D2D1::Point2F(
            location.x,
            location.y - AlertMarkerOuterRadius(selected) - 7.0f);
    }

    std::wstring HitTestAlert(int x, int y) const
    {
        std::wstring bestId;
        double bestDist = 28.0;
        const ViewState view = BuildViewState(bestDist + 8.0);

        for (size_t i = 0; i < m_alerts.size(); ++i) {
            if (!m_alerts[i].hasLocation ||
                !IsGeoPointInView(view, m_alerts[i].latitude, m_alerts[i].longitude))
            {
                continue;
            }

            const D2D1_POINT_2F location =
                GeoToScreen(view, m_alerts[i].latitude, m_alerts[i].longitude);
            const bool selected = (m_alerts[i].id == m_selectedId);
            const D2D1_POINT_2F pt =
                AlertMarkerHeadCenter(location, selected);
            double dx = pt.x - x;
            double dy = pt.y - y;
            double d = std::sqrt(dx * dx + dy * dy);

            if (d < bestDist) {
                bestDist = d;
                bestId = m_alerts[i].id;
            }
        }

        return bestId;
    }

    std::wstring HitTestEarthquake(int x, int y) const
    {
        std::wstring bestId;
        double bestDist = 26.0;
        const ViewState view = BuildViewState(bestDist + 8.0);

        if (m_zoom <= 4 && m_earthquakes.size() > 800)
            return bestId;

        for (const EarthquakeEvent& event : m_earthquakes) {
            if (event.id.empty() || !event.hasLocation || !IsGeoPointInView(view, event.latitude, event.longitude))
                continue;

            D2D1_POINT_2F pt = GeoToScreen(view, event.latitude, event.longitude);
            const double radius = ClampValue(4.0 + event.magnitude * 2.2, 5.0, 22.0) + 6.0;
            const double dx = pt.x - x;
            const double dy = pt.y - y;
            const double d = std::sqrt(dx * dx + dy * dy);

            if (d <= radius && d < bestDist) {
                bestDist = d;
                bestId = event.id;
            }
        }

        return bestId;
    }

    std::wstring HitTestWeatherSystem(int x, int y) const
    {
        std::wstring bestId;
        double bestDist = 30.0;
        const ViewState view = BuildViewState(bestDist + 8.0);

        for (const WeatherSystemEvent& system : m_weatherSystems) {
            if (system.id.empty() || !system.hasLocation || !IsGeoPointInView(view, system.latitude, system.longitude))
                continue;

            D2D1_POINT_2F pt = GeoToScreen(view, system.latitude, system.longitude);
            const double radius = ClampValue(8.0 + system.windKnots * 0.08, 9.0, 22.0) + 7.0;
            const double dx = pt.x - x;
            const double dy = pt.y - y;
            const double d = std::sqrt(dx * dx + dy * dy);

            if (d <= radius && d < bestDist) {
                bestDist = d;
                bestId = system.id;
            }
        }

        return bestId;
    }

    std::optional<WeatherForecastHit> HitTestSelectedWeatherForecast(const ViewState& view, int x, int y) const
    {
        if (m_selectedId.empty())
            return {};
        const auto system = std::find_if(m_weatherSystems.begin(), m_weatherSystems.end(), [&](const auto& item) {
            return item.id == m_selectedId;
        });
        if (system == m_weatherSystems.end())
            return {};

        const auto distanceSquared = [&](double lat, double lon) {
            const auto marker = GeoToScreen(view, lat, lon);
            const float dx = marker.x - x, dy = marker.y - y;
            return dx * dx + dy * dy;
        };
        const bool currentInView = system->hasLocation && IsGeoPointInView(view, system->latitude, system->longitude);
        const float currentRadius = static_cast<float>(ClampValue(8.0 + system->windKnots * 0.08, 9.0, 22.0));
        // The current-position marker is painted on top of the forecast track.
        if (currentInView && distanceSquared(system->latitude, system->longitude) < currentRadius * currentRadius)
            return {};

        const auto systemIndex = static_cast<size_t>(system - m_weatherSystems.begin());
        std::optional<WeatherForecastHit> hit;
        constexpr float hitRadius = 9.0f;
        float nearest = hitRadius * hitRadius;
        bool hasTrackLocation = false;
        for (size_t i = 0; i < system->forecastTrack.size(); ++i) {
            const auto& point = system->forecastTrack[i];
            if (!point.hasLocation)
                continue;
            hasTrackLocation = true;
            if (!IsGeoPointInView(view, point.latitude, point.longitude))
                continue;
            const float d = distanceSquared(point.latitude, point.longitude);
            if (d < nearest) {
                nearest = d;
                hit = WeatherForecastHit{ systemIndex, i };
            }
        }
        if (!hasTrackLocation && currentInView && system->hasForecastLocation &&
            IsGeoPointInView(view, system->forecastLatitude, system->forecastLongitude) &&
            distanceSquared(system->forecastLatitude, system->forecastLongitude) < nearest) {
            hit = WeatherForecastHit{ systemIndex, std::nullopt };
        }
        return hit;
    }

    WeatherWarningHit HitTestWeatherWarning(int x, int y) const
    {
        // Hit the exact badges and markers from the last paint, including
        // clusters. Never offer a hidden area's overlapping hit target.
        const WeatherWarningMarkerPlacement* nearest = nullptr;
        float nearestDistance = 18.0f * 18.0f;
        for (const auto& marker : m_weatherWarningMarkers) {
            const auto& warning = m_weatherWarnings[marker.warningIndex];
            if (warning.id.empty())
                continue;
            if (marker.HasBadge() && PointInRect(x, y, marker.badge))
                return { warning.id, marker.areaAnchor };

            const float dx = marker.center.x - x;
            const float dy = marker.center.y - y;
            const float distance = dx * dx + dy * dy;
            const float hitRadius = marker.radius + 4.0f;
            if (distance <= hitRadius * hitRadius && distance < nearestDistance) {
                nearest = &marker;
                nearestDistance = distance;
            }
        }
        return nearest ? WeatherWarningHit{ m_weatherWarnings[nearest->warningIndex].id, nearest->areaAnchor }
                       : WeatherWarningHit{};
    }

    std::wstring HitTestFlood(int x, int y) const
    {
        std::wstring bestId;
        double bestDist = 28.0;
        const ViewState view = BuildViewState(bestDist + 8.0);

        for (const FloodEvent& flood : m_floods) {
            if (flood.id.empty() || !flood.hasLocation || !IsGeoPointInView(view, flood.latitude, flood.longitude))
                continue;

            D2D1_POINT_2F pt = GeoToScreen(view, flood.latitude, flood.longitude);
            const double radius = 16.0;
            const double dx = pt.x - x;
            const double dy = pt.y - y;
            const double d = std::sqrt(dx * dx + dy * dy);

            if (d <= radius && d < bestDist) {
                bestDist = d;
                bestId = flood.id;
            }
        }

        return bestId;
    }

    D2D1_RECT_F ClampRectToView(D2D1_RECT_F rect, const ViewState& view) const
    {
        const float margin = 8.0f;
        const float width = rect.right - rect.left;
        const float height = rect.bottom - rect.top;
        if (rect.right > view.width - margin) {
            rect.left = static_cast<float>(view.width) - margin - width;
            rect.right = rect.left + width;
        }
        if (rect.left < margin) {
            rect.left = margin;
            rect.right = rect.left + width;
        }
        if (rect.bottom > view.height - margin) {
            rect.top = static_cast<float>(view.height) - margin - height;
            rect.bottom = rect.top + height;
        }
        if (rect.top < margin) {
            rect.top = margin;
            rect.bottom = rect.top + height;
        }
        return rect;
    }

    float MeasureMapTextHeight(const std::wstring& text, IDWriteTextFormat* format, float width) const
    {
        if (!format || text.empty() || !g_dwriteFactory)
            return 0.0f;

        width = ClampValue(width, 1.0f, 4000.0f);
        ComPtr<IDWriteTextLayout> layout;
        if (FAILED(g_dwriteFactory->CreateTextLayout(
            text.c_str(),
            static_cast<UINT32>(text.size()),
            format,
            width,
            4000.0f,
            &layout)))
        {
            return 0.0f;
        }

        DWRITE_TEXT_METRICS metrics{};
        if (FAILED(layout->GetMetrics(&metrics)))
            return 0.0f;
        return metrics.height;
    }

    float MeasureMapTextWidth(const std::wstring& text, IDWriteTextFormat* format, float width) const
    {
        if (!format || text.empty() || !g_dwriteFactory)
            return 0.0f;

        width = ClampValue(width, 1.0f, 4000.0f);
        ComPtr<IDWriteTextLayout> layout;
        if (FAILED(g_dwriteFactory->CreateTextLayout(
            text.c_str(),
            static_cast<UINT32>(text.size()),
            format,
            width,
            4000.0f,
            &layout)))
        {
            return 0.0f;
        }

        DWRITE_TEXT_METRICS metrics{};
        if (FAILED(layout->GetMetrics(&metrics)))
            return 0.0f;
        return metrics.widthIncludingTrailingWhitespace;
    }

    D2D1_RECT_F BuildMeasuredBlipLabelRect(
        const ViewState& view,
        D2D1_POINT_2F anchor,
        float markerRadius,
        const std::wstring& text,
        float minWidth,
        float maxWidth,
        float horizontalPadding,
        float verticalPadding,
        float* contentWidthOut = nullptr,
        float* textHeightOut = nullptr) const
    {
        const float viewMaxWidth = MaxValue(minWidth, static_cast<float>(view.width) - 18.0f);
        maxWidth = ClampValue(maxWidth, minWidth, viewMaxWidth);
        const float naturalWidth = MeasureMapTextWidth(text, m_noteTextFormat.Get(), 4000.0f);
        const float labelWidth = ClampValue(naturalWidth + horizontalPadding * 2.0f, minWidth, maxWidth);
        const float contentWidth = MaxValue(1.0f, labelWidth - horizontalPadding * 2.0f);
        const float textHeight = MaxValue(18.0f, MeasureMapTextHeight(text, m_noteTextFormat.Get(), contentWidth));
        const float labelHeight = MinValue(
            MaxValue(28.0f, textHeight + verticalPadding * 2.0f),
            MaxValue(28.0f, static_cast<float>(view.height) - 18.0f));

        D2D1_RECT_F rect = D2D1::RectF(
            anchor.x + markerRadius + 8.0f,
            anchor.y - labelHeight * 0.5f,
            anchor.x + markerRadius + 8.0f + labelWidth,
            anchor.y + labelHeight * 0.5f);

        if (rect.right > static_cast<float>(view.width) - 8.0f)
            rect = D2D1::RectF(anchor.x - markerRadius - 8.0f - labelWidth, rect.top, anchor.x - markerRadius - 8.0f, rect.bottom);
        rect = ClampRectToView(rect, view);

        if (contentWidthOut)
            *contentWidthOut = contentWidth;
        if (textHeightOut)
            *textHeightOut = textHeight;
        return rect;
    }

    void DrawMeasuredBlipLabel(
        const ViewState& view,
        D2D1_POINT_2F anchor,
        float markerRadius,
        const std::wstring& text,
        ID2D1Brush* stroke,
        float minWidth,
        float maxWidth,
        const std::vector<D2D1_RECT_F>* avoid = nullptr)
    {
        if (!m_rt || !m_noteTextFormat || text.empty())
            return;

        float textH = 0.0f;
        const float padX = 9.0f;
        const float padY = 6.0f;
        D2D1_RECT_F rect = BuildMeasuredBlipLabelRect(view, anchor, markerRadius, text, minWidth, maxWidth, padX, padY, nullptr, &textH);
        if (avoid && !avoid->empty()) {
            const float w = rect.right - rect.left;
            const float h = rect.bottom - rect.top;
            const float offset = markerRadius + 8.0f;
            const D2D1_RECT_F candidates[]{
                rect,
                D2D1::RectF(anchor.x + offset, anchor.y - h * 0.5f, anchor.x + offset + w, anchor.y + h * 0.5f),
                D2D1::RectF(anchor.x - offset - w, anchor.y - h * 0.5f, anchor.x - offset, anchor.y + h * 0.5f),
                D2D1::RectF(anchor.x - w * 0.5f, anchor.y + offset, anchor.x + w * 0.5f, anchor.y + offset + h),
                D2D1::RectF(anchor.x - w * 0.5f, anchor.y - offset - h, anchor.x + w * 0.5f, anchor.y - offset)
            };
            float leastOverlap = w * h * static_cast<float>(avoid->size() + 1);
            for (const D2D1_RECT_F& raw : candidates) {
                const auto candidate = ClampRectToView(raw, view);
                float overlap = 0.0f;
                for (const auto& occupied : *avoid)
                    overlap += RectIntersectionArea(candidate, occupied);
                if (overlap < leastOverlap) {
                    leastOverlap = overlap;
                    rect = candidate;
                    if (overlap == 0.0f)
                        break;
                }
            }
        }
        const D2D1_ROUNDED_RECT rounded = D2D1::RoundedRect(rect, 7.0f, 7.0f);
        m_rt->FillRoundedRectangle(rounded, m_panelBrush.Get());
        m_rt->DrawRoundedRectangle(rounded, stroke ? stroke : m_borderBrush.Get(), 1.2f);

        D2D1_RECT_F textRect = D2D1::RectF(rect.left + padX, rect.top + padY, rect.right - padX, rect.top + padY + textH + 2.0f);
        m_rt->DrawTextW(text.c_str(), static_cast<UINT32>(text.size()), m_noteTextFormat.Get(), textRect, m_textBrush.Get(), D2D1_DRAW_TEXT_OPTIONS_CLIP);
    }

    D2D1_RECT_F BuildNoteBubbleRect(const ViewState& view, D2D1_POINT_2F anchor, float width, float height) const
    {
        // Choose the anchor side the same way for the editor and the smaller
        // saved bubble. Finishing the text mustn't move the note across its pin.
        const float spaceRight = view.width - anchor.x - 18.0f;
        const bool placeLeft = spaceRight < kNoteEditorWidth && anchor.x - 20.0f > spaceRight;
        const float spaceAbove = anchor.y + 12.0f;
        const bool placeBelow = spaceAbove < kNoteEditorMinHeight && view.height - anchor.y - 26.0f > spaceAbove;
        const float left = placeLeft ? anchor.x - 12.0f - width : anchor.x + 10.0f;
        const float top = placeBelow ? anchor.y + 18.0f : anchor.y + 20.0f - height;
        const auto rect = ClampRectToView(D2D1::RectF(left, top, left + width, top + height), view);
        return ClampRectToView(AvoidActiveNotification(rect), view);
    }

    static D2D1_POINT_2F NoteBubbleAttachment(const D2D1_RECT_F& rect, D2D1_POINT_2F anchor)
    {
        return D2D1::Point2F(
            ClampValue(anchor.x, rect.left + 8.0f, rect.right - 8.0f),
            ClampValue(anchor.y, rect.top + 8.0f, rect.bottom - 8.0f));
    }

    // A wide view can show the same longitude in more than one world copy.
    // Paint and hit-test those copies without creating duplicate saved notes.
    template<typename Visit>
    bool VisitVisibleNoteAnchors(const ViewState& view, double lat, double lon, Visit&& visit) const
    {
        if (!std::isfinite(lat) || !std::isfinite(lon))
            return false;
        lon = std::fmod(lon, 360.0);
        const auto world = GeoToWorld(lat, lon, m_zoom);
        const double worldWidth = WorldPixelSizeForZoom(m_zoom);
        const double y = ClampValue(world.y, 0.0, worldWidth) - view.centerWorld.y + view.height * 0.5;
        if (y < 0.0 || y > view.height)
            return false;
        const double x = world.x - view.centerWorld.x + view.width * 0.5;
        const double firstCopy = std::ceil(-x / worldWidth);
        const double lastCopy = std::floor((view.width - x) / worldWidth);
        for (double copy = firstCopy; copy <= lastCopy; ++copy) {
            const auto anchor = D2D1::Point2F(static_cast<float>(x + copy * worldWidth), static_cast<float>(y));
            if (visit(anchor, lon + copy * 360.0))
                return true;
        }
        return false;
    }

    D2D1_POINT_2F NoteEditorAnchor(const ViewState& view) const
    {
        // The draft remembers the longitude of the exact world copy clicked.
        const auto world = GeoToWorld(m_noteEditorLat, m_noteEditorLon, m_zoom);
        const auto x = world.x - view.centerWorld.x + view.width * 0.5;
        if (x >= 0.0 && x <= view.width) {
            return D2D1::Point2F(static_cast<float>(x),
                static_cast<float>(world.y - view.centerWorld.y + view.height * 0.5));
        }
        return GeoToScreen(view, m_noteEditorLat, m_noteEditorLon);
    }

    std::wstring NoteDisplayText(const MapNote& note) const
    {
        std::wstring text = note.text;
        if (!note.author.empty())
            text = note.author + L": " + text;
        if (text.size() > 220)
            text = text.substr(0, 217) + L"...";
        return text;
    }

    float NoteBubbleHeightForText(const std::wstring& text) const
    {
        if (!m_noteTextFormat || text.empty())
            return kNoteBubbleHeight;

        const float contentW = MaxValue(1.0f, kNoteBubbleWidth - 44.0f);
        const float textH = MaxValue(18.0f, MeasureMapTextHeight(text, m_noteTextFormat.Get(), contentW));
        return ClampValue(textH + 24.0f, kNoteBubbleHeight, kNoteBubbleMaxHeight);
    }

    D2D1_RECT_F BuildResetViewButtonRect() const
    {
        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        const float buttonW = 120.0f;
        const float buttonH = 32.0f;
        return D2D1::RectF(panel.left + 142.0f, panel.top + 44.0f, panel.left + 142.0f + buttonW, panel.top + 44.0f + buttonH);
    }

    D2D1_RECT_F BuildFitAlertsButtonRect() const
    {
        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        const float buttonW = 120.0f;
        const float buttonH = 32.0f;
        return D2D1::RectF(panel.left + 12.0f, panel.top + 44.0f, panel.left + 12.0f + buttonW, panel.top + 44.0f + buttonH);
    }

    D2D1_RECT_F BuildMapDisplayUkButtonRect() const
    {
        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        return D2D1::RectF(panel.left + 12.0f, panel.top + 92.0f, panel.left + 132.0f, panel.top + 124.0f);
    }

    D2D1_RECT_F BuildMapDisplayWorldButtonRect() const
    {
        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        return D2D1::RectF(panel.left + 142.0f, panel.top + 92.0f, panel.left + 262.0f, panel.top + 124.0f);
    }

    D2D1_RECT_F AvoidActiveNotification(D2D1_RECT_F rect) const
    {
        if (!m_avoidOverlaysForNotifications ||
            !m_hasActiveNotification ||
            !m_hasLastActiveNotificationRect)
        {
            return rect;
        }

        const D2D1_RECT_F& notification = m_lastActiveNotificationRect;
        const bool overlapsHorizontally =
            rect.left < notification.right && rect.right > notification.left;
        const bool overlapsVertically =
            rect.top < notification.bottom + kOverlayUiGap &&
            rect.bottom > notification.top;
        if (!overlapsHorizontally || !overlapsVertically)
            return rect;

        const float shiftY = notification.bottom + kOverlayUiGap - rect.top;
        rect.top += shiftY;
        rect.bottom += shiftY;
        return rect;
    }

    static void OffsetOverlayRect(D2D1_RECT_F& rect, float dx, float dy)
    {
        rect.left += dx;
        rect.right += dx;
        rect.top += dy;
        rect.bottom += dy;
    }

    D2D1_RECT_F BuildToolbarPanelRect() const
    {
        const float left = 18.0f + m_toolbarPanelOffsetX;
        const float top = 18.0f + m_toolbarPanelOffsetY;
        return AvoidActiveNotification(D2D1::RectF(left, top, left + kMapControlsWidth, top + kMapControlsHeight));
    }

    D2D1_RECT_F BuildToolbarCloseButtonRect() const
    {
        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        return D2D1::RectF(panel.right - 34.0f, panel.top + 10.0f, panel.right - 10.0f, panel.top + 34.0f);
    }

    D2D1_RECT_F BuildToolbarDragRect() const
    {
        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        const D2D1_RECT_F closeRect = BuildToolbarCloseButtonRect();
        return D2D1::RectF(panel.left + 12.0f, panel.top, closeRect.left - 6.0f, panel.top + 38.0f);
    }

    struct CountdownLayout
    {
        D2D1_RECT_F panelRect{};
        D2D1_RECT_F closeRect{};
        D2D1_RECT_F dragRect{};
        D2D1_RECT_F timeRect{};
        std::array<D2D1_RECT_F, 3> presetRects{};
        D2D1_RECT_F actionRect{};
        bool hasPanel = false;
    };

    CountdownLayout BuildCountdownLayout(const ViewState& view, ULONGLONG now = GetTickCount64()) const
    {
        CountdownLayout layout;
        if (!m_showCountdownPanel)
            return layout;

        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = MinValue(310.0f, MaxValue(250.0f, width - kOverlayUiMargin * 2.0f));
        const float panelH = MinValue(198.0f, MaxValue(188.0f, height - kOverlayUiMargin * 2.0f));
        const float baseLeft = kOverlayUiMargin + 304.0f;
        const float baseTop = kOverlayUiMargin;
        const float left = ClampValue(
            baseLeft + m_countdownPanelOffsetX,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - panelW));
        const float lastTop = MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH);
        float top = ClampValue(
            baseTop + m_countdownPanelOffsetY,
            kOverlayUiMargin,
            lastTop);
        if (m_countdownCompleted && !m_draggingCountdownPanel) {
            const auto attention = m_countdownAttention.At(now);
            const float down = lastTop - top, up = top - kOverlayUiMargin;
            top += attention.nudge * (down >= up ? MinValue(9.0f, down) : -MinValue(9.0f, up));
        }

        layout.panelRect = D2D1::RectF(left, top, left + panelW, top + panelH);
        layout.closeRect = D2D1::RectF(layout.panelRect.right - 34.0f, top + 10.0f, layout.panelRect.right - 10.0f, top + 34.0f);
        layout.dragRect = D2D1::RectF(left + kOverlayUiPadding, top, layout.closeRect.left - 8.0f, top + 42.0f);
        layout.timeRect = D2D1::RectF(left + kOverlayUiPadding, top + 42.0f, layout.panelRect.right - kOverlayUiPadding, top + 108.0f);
        const float presetGap = 7.0f;
        const float presetWidth = (panelW - kOverlayUiPadding * 2.0f - presetGap * 2.0f) / 3.0f;
        for (size_t i = 0; i < layout.presetRects.size(); ++i) {
            const float presetLeft = left + kOverlayUiPadding + static_cast<float>(i) * (presetWidth + presetGap);
            layout.presetRects[i] = D2D1::RectF(presetLeft, top + 112.0f, presetLeft + presetWidth, top + 146.0f);
        }
        layout.actionRect = D2D1::RectF(left + kOverlayUiPadding, top + 153.0f, layout.panelRect.right - kOverlayUiPadding, layout.panelRect.bottom - kOverlayUiPadding);
        layout.hasPanel = true;

        const D2D1_RECT_F avoided = AvoidActiveNotification(layout.panelRect);
        const float dx = avoided.left - layout.panelRect.left;
        const float dy = avoided.top - layout.panelRect.top;
        layout.panelRect = avoided;
        OffsetOverlayRect(layout.closeRect, dx, dy);
        OffsetOverlayRect(layout.dragRect, dx, dy);
        OffsetOverlayRect(layout.timeRect, dx, dy);
        for (D2D1_RECT_F& rect : layout.presetRects)
            OffsetOverlayRect(rect, dx, dy);
        OffsetOverlayRect(layout.actionRect, dx, dy);
        return layout;
    }

    void ClampCountdownPanelOffsets(const ViewState& view)
    {
        if (!m_showCountdownPanel)
            return;

        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = MinValue(310.0f, MaxValue(250.0f, width - kOverlayUiMargin * 2.0f));
        const float panelH = MinValue(198.0f, MaxValue(188.0f, height - kOverlayUiMargin * 2.0f));
        const float baseLeft = kOverlayUiMargin + 304.0f;
        const float baseTop = kOverlayUiMargin;
        const float left = ClampValue(baseLeft + m_countdownPanelOffsetX, kOverlayUiMargin, MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - panelW));
        const float top = ClampValue(baseTop + m_countdownPanelOffsetY, kOverlayUiMargin, MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH));
        m_countdownPanelOffsetX = left - baseLeft;
        m_countdownPanelOffsetY = top - baseTop;
    }

    static bool TryParseCountdownText(const std::wstring& text, ULONGLONG& milliseconds)
    {
        std::vector<unsigned long long> parts;
        std::wstring part;
        for (size_t i = 0; i <= text.size(); ++i) {
            const wchar_t ch = i < text.size() ? text[i] : L':';
            if (ch == L':') {
                if (part.empty())
                    return false;
                try {
                    parts.push_back(std::stoull(part));
                }
                catch (...) {
                    return false;
                }
                part.clear();
            }
            else if (iswdigit(ch)) {
                part.push_back(ch);
            }
            else {
                return false;
            }
        }
        if (parts.empty() || parts.size() > 3)
            return false;
        if (parts.size() >= 2 && parts.back() >= 60)
            return false;
        if (parts.size() == 3 && parts[1] >= 60)
            return false;

        unsigned long long seconds = 0;
        if (parts.size() == 1)
            seconds = parts[0] * 60;
        else if (parts.size() == 2)
            seconds = parts[0] * 60 + parts[1];
        else
            seconds = parts[0] * 3600 + parts[1] * 60 + parts[2];
        seconds = std::min<unsigned long long>(seconds, 99ULL * 3600ULL + 59ULL * 60ULL + 59ULL);
        if (seconds == 0)
            return false;
        milliseconds = seconds * 1000ULL;
        return true;
    }

    static std::wstring FormatCountdown(ULONGLONG milliseconds)
    {
        const ULONGLONG totalSeconds = (milliseconds + 999ULL) / 1000ULL;
        const ULONGLONG hours = totalSeconds / 3600ULL;
        const ULONGLONG minutes = (totalSeconds / 60ULL) % 60ULL;
        const ULONGLONG seconds = totalSeconds % 60ULL;
        wchar_t buffer[32]{};
        if (hours > 0)
            swprintf_s(buffer, L"%02llu:%02llu:%02llu", hours, minutes, seconds);
        else
            swprintf_s(buffer, L"%02llu:%02llu", minutes, seconds);
        return buffer;
    }

    void RefreshCountdownFromText()
    {
        ULONGLONG value = 0;
        if (TryParseCountdownText(m_countdownDurationText, value)) {
            m_countdownRemainingMs = value;
            m_countdownInputValid = true;
        }
        else {
            m_countdownInputValid = false;
        }
    }

    std::wstring& CountdownEditText()
    {
        if (m_countdownEditingPreset >= 0 &&
            m_countdownEditingPreset < static_cast<int>(m_countdownPresets.size()))
        {
            return m_countdownPresets[static_cast<size_t>(m_countdownEditingPreset)];
        }
        return m_countdownDurationText;
    }

    void RefreshCountdownFromActiveEdit()
    {
        ULONGLONG value = 0;
        const std::wstring& text = CountdownEditText();
        if (TryParseCountdownText(text, value)) {
            m_countdownRemainingMs = value;
            m_countdownDurationText = text;
            m_countdownInputValid = true;
        }
        else {
            m_countdownInputValid = false;
        }
    }

    void CommitCountdownEdit(bool accept)
    {
        if (m_overlayInputFocus != OverlayInputFocus::Countdown)
            return;

        std::wstring& text = CountdownEditText();
        ULONGLONG value = 0;
        if (!accept || !TryParseCountdownText(text, value)) {
            text = m_countdownEditOriginalText;
            if (!TryParseCountdownText(text, value)) {
                text = L"05:00";
                value = 5ULL * 60ULL * 1000ULL;
            }
        }

        text = FormatCountdown(value);
        m_countdownDurationText = text;
        m_countdownRemainingMs = value;
        m_countdownInputValid = true;
        m_countdownStarted = false;
        m_countdownCompleted = false;
        if (m_countdownEditingPreset >= 0 && m_onCountdownPresetsChanged)
            m_onCountdownPresetsChanged(m_countdownPresets);
        m_countdownEditingPreset = -1;
        m_countdownReplaceOnType = false;
    }

    void BeginCountdownEdit(int presetIndex)
    {
        if (m_countdownRunning)
            return;

        if (m_overlayInputFocus == OverlayInputFocus::Countdown)
            CommitCountdownEdit(true);

        m_countdownEditingPreset = presetIndex;
        if (presetIndex < 0)
            m_countdownDurationText = FormatCountdown(m_countdownRemainingMs);
        else
            RefreshCountdownFromActiveEdit();
        m_countdownEditOriginalText = CountdownEditText();
        m_countdownStarted = false;
        ClearCountdownAttention();
        m_countdownReplaceOnType = true;
        SetOverlayInputFocus(OverlayInputFocus::Countdown);
    }

    void ApplyCountdownPreset(size_t presetIndex)
    {
        if (presetIndex >= m_countdownPresets.size() || m_countdownRunning)
            return;

        ULONGLONG value = 0;
        if (!TryParseCountdownText(m_countdownPresets[presetIndex], value))
            return;

        KillTimer(m_hwnd, kCountdownTimer);
        m_countdownDurationText = FormatCountdown(value);
        m_countdownRemainingMs = value;
        m_countdownInputValid = true;
        m_countdownStarted = false;
        ClearCountdownAttention();
        m_countdownWarningPlayed = false;
        ClearOverlayInputFocus();
        Invalidate();
    }

    void ToggleCountdown()
    {
        if (m_countdownCompleted) {
            ResetCountdown();
            return;
        }

        if (m_countdownRunning) {
            const ULONGLONG now = GetTickCount64();
            if (now >= m_countdownEndTick) {
                UpdateCountdown();
                return;
            }
            m_countdownRemainingMs = m_countdownEndTick - now;
            m_countdownRunning = false;
            KillTimer(m_hwnd, kCountdownTimer);
            Invalidate();
            return;
        }

        if (m_countdownRemainingMs == 0)
            RefreshCountdownFromText();
        if (!m_countdownInputValid || m_countdownRemainingMs == 0)
            return;

        m_countdownEndTick = GetTickCount64() + m_countdownRemainingMs;
        m_countdownRunning = true;
        m_countdownStarted = true;
        m_countdownCompleted = false;
        m_countdownWarningPlayed = m_countdownRemainingMs <= 10000;
        SetTimer(m_hwnd, kCountdownTimer, 100, nullptr);
        PlaySoundCue(SoundCue::TimerStart);
        ClearOverlayInputFocus();
        Invalidate();
    }

    void ClearCountdownAttention()
    {
        if (m_countdownCompleted)
            StopCountdownAlarm();
        m_countdownCompleted = false;
        m_countdownAttention.Stop();
    }

    void ResetCountdown()
    {
        KillTimer(m_hwnd, kCountdownTimer);
        m_countdownRunning = false;
        m_countdownStarted = false;
        ClearCountdownAttention();
        m_countdownWarningPlayed = false;
        RefreshCountdownFromText();
        Invalidate();
    }

    void UpdateCountdown()
    {
        if (!m_countdownRunning) {
            KillTimer(m_hwnd, kCountdownTimer);
            return;
        }

        const ULONGLONG now = GetTickCount64();
        m_countdownRemainingMs = now >= m_countdownEndTick ? 0 : m_countdownEndTick - now;
        if (!m_countdownWarningPlayed && m_countdownRemainingMs <= 10000 && m_countdownRemainingMs > 0) {
            m_countdownWarningPlayed = true;
            PlaySoundCue(SoundCue::TimerWarning);
        }
        if (m_countdownRemainingMs == 0) {
            KillTimer(m_hwnd, kCountdownTimer);
            m_countdownRunning = false;
            m_countdownCompleted = true;
            BOOL animate = TRUE;
            SystemParametersInfoW(SPI_GETCLIENTAREAANIMATION, 0, &animate, 0);
            m_countdownAttention.Start(now, animate != FALSE);
            if (m_showCountdownPanel) {
                BringOverlayPanelToFront(OverlayPanelKind::Countdown);
                if (m_countdownAttention.Active(now))
                    EnsureOverlayAnimationTimer();
            }
            PlaySoundCue(SoundCue::TimerComplete);
        }
        Invalidate();
    }

    bool HitCountdownInterface(int x, int y) const
    {
        const CountdownLayout layout = BuildCountdownLayout(BuildViewState());
        return layout.hasPanel && PointInRect(x, y, layout.panelRect);
    }

    bool HandleCountdownPointerDown(int x, int y)
    {
        const CountdownLayout layout = BuildCountdownLayout(BuildViewState());
        if (!layout.hasPanel || !PointInRect(x, y, layout.panelRect))
            return false;

        if (PointInRect(x, y, layout.closeRect)) {
            if (m_onPanelClose)
                m_onPanelClose(L"countdown_timer");
            else
                SetCountdownVisible(false);
            return true;
        }
        if (PointInRect(x, y, layout.dragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingCountdownPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }
        if (PointInRect(x, y, layout.actionRect)) {
            ToggleCountdown();
            return true;
        }
        if (!m_countdownRunning) {
            for (size_t i = 0; i < layout.presetRects.size(); ++i) {
                if (PointInRect(x, y, layout.presetRects[i])) {
                    ApplyCountdownPreset(i);
                    return true;
                }
            }
        }
        if (!m_countdownRunning && PointInRect(x, y, layout.timeRect)) {
            BeginCountdownEdit(-1);
            return true;
        }
        ClearOverlayInputFocus();
        return true;
    }

    bool HandleCountdownRightClick(int x, int y)
    {
        const CountdownLayout layout = BuildCountdownLayout(BuildViewState());
        if (!layout.hasPanel)
            return false;

        if (!m_countdownRunning) {
            for (size_t i = 0; i < layout.presetRects.size(); ++i) {
                if (!PointInRect(x, y, layout.presetRects[i]))
                    continue;
                HideOverlayContextMenus();
                m_countdownPresetContextMenuVisible = true;
                m_countdownPresetContextMenuIndex = i;
                m_countdownPresetContextMenuRect = BuildOverlayContextMenuRect(x, y, 144.0f, 48.0f);
                ClearOverlayInputFocus();
                Invalidate();
                return true;
            }
        }

        if (PointInRect(x, y, layout.timeRect)) {
            ResetCountdown();
            ClearOverlayInputFocus();
            return true;
        }
        return false;
    }

    bool HandleCountdownKeyDown(WPARAM key)
    {
        if (m_overlayInputFocus != OverlayInputFocus::Countdown || m_countdownRunning)
            return false;
        if (key == VK_RETURN) {
            CommitCountdownEdit(true);
            ClearOverlayInputFocus();
            return true;
        }
        if (key == VK_ESCAPE) {
            CommitCountdownEdit(false);
            ClearOverlayInputFocus();
            return true;
        }
        if (key == VK_BACK) {
            std::wstring& editText = CountdownEditText();
            if (m_countdownReplaceOnType) {
                editText.clear();
                m_countdownReplaceOnType = false;
            }
            else if (!editText.empty()) {
                editText.pop_back();
            }
            m_countdownStarted = false;
            m_countdownCompleted = false;
            RefreshCountdownFromActiveEdit();
            Invalidate();
            return true;
        }
        return false;
    }

    bool HandleCountdownChar(WPARAM ch)
    {
        if (m_overlayInputFocus != OverlayInputFocus::Countdown || m_countdownRunning)
            return false;
        if (ch == L'\r' || ch == L'\n' || ch == L'\b' || ch == 27)
            return true;
        std::wstring& editText = CountdownEditText();
        if ((iswdigit(static_cast<wchar_t>(ch)) || ch == L':') &&
            (m_countdownReplaceOnType || editText.size() < 8)) {
            if (m_countdownReplaceOnType) {
                editText.clear();
                m_countdownReplaceOnType = false;
            }
            editText.push_back(static_cast<wchar_t>(ch));
            m_countdownStarted = false;
            m_countdownCompleted = false;
            RefreshCountdownFromActiveEdit();
            Invalidate();
        }
        return true;
    }

    void DrawCountdownPanel(const ViewState& view)
    {
        if (!m_showCountdownPanel || !m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;
        const auto now = GetTickCount64();
        const CountdownLayout layout = BuildCountdownLayout(view, now);
        if (!layout.hasPanel)
            return;

        const float pulse = m_countdownAttention.At(now).pulse;
        const OverlayPanelAccent alarmAccent{
            D2D1::ColorF(0.98f, 0.24f, 0.24f, 1.0f),
            0.19f + 0.14f * pulse,
            0.62f + 0.28f * pulse,
            1.8f + 1.6f * pulse
        };
        m_overlayUi.DrawGlassPanel(layout.panelRect, 12.0f, m_countdownCompleted ? &alarmAccent : nullptr);
        m_overlayUi.DrawButton(MakeOverlayButton(L"X", layout.closeRect));
        m_overlayUi.DrawLabel(
            m_countdownCompleted ? L"Countdown Timer \u2014 Time's up" : L"Countdown Timer",
            m_overlayUi.TitleFormat(),
            D2D1::RectF(layout.panelRect.left + kOverlayUiPadding, layout.panelRect.top + 10.0f, layout.closeRect.left - 8.0f, layout.panelRect.top + 36.0f));
        const bool editing = m_overlayInputFocus == OverlayInputFocus::Countdown;
        const bool editingMainTime = editing && m_countdownEditingPreset < 0;
        const std::wstring timeText = editingMainTime
            ? m_countdownDurationText + (((GetTickCount64() / 550) % 2 == 0) ? L"|" : L"")
            : FormatCountdown(m_countdownRemainingMs);
        if (editingMainTime || IsOverlayHot(layout.timeRect)) {
            m_rt->DrawRoundedRectangle(
                D2D1::RoundedRect(layout.timeRect, 7.0f, 7.0f),
                m_overlayUi.AccentBrush(),
                editingMainTime ? 1.8f : 1.0f);
        }
        m_overlayUi.DrawLabel(
            timeText.empty() ? L"00:00" : timeText,
            m_overlayUi.LargeFormat(),
            layout.timeRect,
            m_countdownInputValid || !editingMainTime ? nullptr : m_severeBrush.Get());

        for (size_t i = 0; i < layout.presetRects.size(); ++i) {
            const bool editingPreset = editing && m_countdownEditingPreset == static_cast<int>(i);
            std::wstring presetText = m_countdownPresets[i];
            if (editingPreset && (GetTickCount64() / 550) % 2 == 0)
                presetText += L"|";
            m_overlayUi.DrawButton(MakeOverlayButton(
                presetText,
                layout.presetRects[i],
                !m_countdownRunning));
            if (editingPreset) {
                m_rt->DrawRoundedRectangle(
                    D2D1::RoundedRect(layout.presetRects[i], 7.0f, 7.0f),
                    m_countdownInputValid ? m_overlayUi.AccentBrush() : m_severeBrush.Get(),
                    2.0f);
            }
        }

        const wchar_t* actionText = m_countdownRunning
            ? L"Pause"
            : (m_countdownCompleted ? L"Dismiss" : (m_countdownStarted ? L"Resume" : L"Start"));
        m_overlayUi.DrawButton(MakeOverlayButton(
            actionText,
            layout.actionRect,
            m_countdownCompleted || m_countdownRunning || m_countdownInputValid));
    }

    void SetOverlayInputFocus(OverlayInputFocus focus)
    {
        if (m_overlayInputFocus == OverlayInputFocus::Countdown &&
            focus != OverlayInputFocus::Countdown)
        {
            CommitCountdownEdit(true);
        }
        if (focus != OverlayInputFocus::Countdown)
            m_countdownReplaceOnType = false;
        m_overlayInputFocus = focus;
        m_responderChatInputFocused = focus == OverlayInputFocus::ResponderChat;
        m_privateChatInputFocused = focus == OverlayInputFocus::PrivateChat;
        Invalidate();
    }

    void ClearOverlayInputFocus()
    {
        SetOverlayInputFocus(OverlayInputFocus::None);
    }

    D2D1_RECT_F BuildNoteCloseRect(const D2D1_RECT_F& bubble) const
    {
        return D2D1::RectF(bubble.right - 24.0f, bubble.top + 6.0f, bubble.right - 6.0f, bubble.top + 24.0f);
    }

    D2D1_RECT_F BuildNoteEditorRect(const ViewState& view) const
    {
        const D2D1_POINT_2F anchor = NoteEditorAnchor(view);
        float textHeight = 46.0f;
        if (m_overlayUi.BodyFormat()) {
            const float textWidth = kNoteEditorWidth - 44.0f;
            textHeight = MaxValue(46.0f, m_overlayUi.MeasureTextHeight(m_noteEditorText.empty() ? L" " : m_noteEditorText, m_overlayUi.BodyFormat(), textWidth));
        }
        const float desiredHeight = 42.0f + textHeight + 78.0f;
        const float maxHeight = MaxValue(kNoteEditorMinHeight, static_cast<float>(view.height) - 28.0f);
        const float height = ClampValue(desiredHeight, kNoteEditorMinHeight, MinValue(360.0f, maxHeight));
        return BuildNoteBubbleRect(view, anchor, kNoteEditorWidth, height);
    }

    void StartDraftNoteAt(double lat, double lon)
    {
        m_noteEditorMode = NoteEditorMode::New;
        m_noteEditorIndex = static_cast<size_t>(-1);
        m_noteEditorLat = ClampValue(lat, -kMaxMercatorLat, kMaxMercatorLat);
        m_noteEditorLon = lon;
        m_noteEditorText.clear();
        m_noteEditorCursor = 0;
        BringOverlayPanelToFront(OverlayPanelKind::NoteEditor);
        SetOverlayInputFocus(OverlayInputFocus::NoteEditor);
        SetFocus(m_hwnd);
        Invalidate();
    }

    void StartEditNote(size_t index, double displayLongitude)
    {
        if (index >= m_notes.size())
            return;

        m_noteEditorMode = NoteEditorMode::Edit;
        m_noteEditorIndex = index;
        m_noteEditorLat = m_notes[index].latitude;
        m_noteEditorLon = displayLongitude;
        m_noteEditorText = m_notes[index].text;
        m_noteEditorCursor = m_noteEditorText.size();
        SetOverlayInputFocus(OverlayInputFocus::NoteEditor);
        SetFocus(m_hwnd);
        Invalidate();
    }

    void CancelNoteEditor()
    {
        m_noteEditorMode = NoteEditorMode::None;
        m_noteEditorIndex = static_cast<size_t>(-1);
        m_noteEditorText.clear();
        m_noteEditorCursor = 0;
        if (m_overlayInputFocus == OverlayInputFocus::NoteEditor)
            ClearOverlayInputFocus();
        Invalidate();
    }

    void CommitNoteEditor()
    {
        std::wstring text = Trim(m_noteEditorText);
        if (text.empty()) {
            CancelNoteEditor();
            return;
        }

        if (m_noteEditorMode == NoteEditorMode::New) {
            if (m_onNoteCreate)
                m_onNoteCreate(text, m_noteEditorLat, NormalizeLongitude(m_noteEditorLon));
        }
        else if (m_noteEditorMode == NoteEditorMode::Edit) {
            if (m_onNoteUpdate && m_noteEditorIndex < m_notes.size())
                m_onNoteUpdate(m_noteEditorIndex, text);
        }
        CancelNoteEditor();
    }

    void DeleteNoteAt(size_t index)
    {
        if (index >= m_notes.size())
            return;

        if (m_onNoteDelete)
            m_onNoteDelete(index);
        if (m_noteEditorMode == NoteEditorMode::Edit && m_noteEditorIndex == index)
            CancelNoteEditor();
        Invalidate();
    }

    void InsertNoteEditorText(wchar_t ch)
    {
        if (m_noteEditorMode == NoteEditorMode::None)
            return;
        if (ch < 32 && ch != L'\n' && ch != L'\r')
            return;
        if (ch == L'\r')
            ch = L'\n';

        m_noteEditorCursor = MinValue(m_noteEditorCursor, m_noteEditorText.size());
        m_noteEditorText.insert(m_noteEditorText.begin() + static_cast<std::ptrdiff_t>(m_noteEditorCursor), ch);
        ++m_noteEditorCursor;
        Invalidate();
    }

    bool HandleNoteEditorKeyDown(WPARAM key)
    {
        if (m_noteEditorMode == NoteEditorMode::None)
            return false;

        switch (key) {
        case VK_ESCAPE:
            CancelNoteEditor();
            return true;
        case VK_RETURN:
            if (GetKeyState(VK_CONTROL) & 0x8000) {
                CommitNoteEditor();
                return true;
            }
            return false;
        case VK_BACK:
            if (m_noteEditorCursor > 0 && !m_noteEditorText.empty()) {
                m_noteEditorText.erase(m_noteEditorText.begin() + static_cast<std::ptrdiff_t>(m_noteEditorCursor - 1));
                --m_noteEditorCursor;
                Invalidate();
            }
            return true;
        case VK_DELETE:
            if (m_noteEditorCursor < m_noteEditorText.size()) {
                m_noteEditorText.erase(m_noteEditorText.begin() + static_cast<std::ptrdiff_t>(m_noteEditorCursor));
                Invalidate();
            }
            return true;
        case VK_LEFT:
            if (m_noteEditorCursor > 0) {
                --m_noteEditorCursor;
                Invalidate();
            }
            return true;
        case VK_RIGHT:
            if (m_noteEditorCursor < m_noteEditorText.size()) {
                ++m_noteEditorCursor;
                Invalidate();
            }
            return true;
        case VK_HOME:
            m_noteEditorCursor = 0;
            Invalidate();
            return true;
        case VK_END:
            m_noteEditorCursor = m_noteEditorText.size();
            Invalidate();
            return true;
        }
        return false;
    }

    bool HandleNoteEditorChar(WPARAM ch)
    {
        if (m_noteEditorMode == NoteEditorMode::None)
            return false;
        if (ch == L'\b' || ch == 0x1B)
            return true;
        InsertNoteEditorText(static_cast<wchar_t>(ch));
        return true;
    }

    struct NoteHit
    {
        bool hit = false;
        bool close = false;
        size_t index = 0;
        double displayLongitude = 0.0;
    };

    NoteHit HitTestNote(int x, int y) const
    {
        NoteHit result;
        const ViewState view = BuildViewState();

        for (size_t i = m_notes.size(); i > 0; --i) {
            const size_t index = i - 1;
            if (m_noteEditorMode == NoteEditorMode::Edit && m_noteEditorIndex == index)
                continue;
            const MapNote& note = m_notes[index];
            if (VisitVisibleNoteAnchors(view, note.latitude, note.longitude, [&](D2D1_POINT_2F anchor, double lon) {
                const auto rect = BuildNoteBubbleRect(view, anchor, kNoteBubbleWidth, NoteBubbleHeightForText(NoteDisplayText(note)));
                if (!PointInRect(x, y, rect))
                    return false;
                result = { true, PointInRect(x, y, BuildNoteCloseRect(rect)), index, lon };
                return true;
            })) {
                return result;
            }
        }

        return result;
    }

    bool HitNoteInterface(int x, int y) const
    {
        if (m_showToolbarPanel && PointInRect(x, y, BuildToolbarPanelRect()))
            return true;
        if (m_noteEditorMode != NoteEditorMode::None) {
            D2D1_RECT_F editor = BuildNoteEditorRect(BuildViewState());
            if (PointInRect(x, y, editor))
                return true;
        }
        return HitTestNote(x, y).hit;
    }

    bool HandleMapControlsPointerDown(int x, int y)
    {
        if (PointInRect(x, y, BuildToolbarCloseButtonRect())) {
            ClearOverlayInputFocus();
            if (m_onPanelClose)
                m_onPanelClose(L"map_controls");
            Invalidate();
            return true;
        }
        if (PointInRect(x, y, BuildToolbarDragRect())) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingToolbarPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            Invalidate();
            return true;
        }
        if (PointInRect(x, y, BuildResetViewButtonRect())) {
            ResetView();
            return true;
        }
        if (PointInRect(x, y, BuildFitAlertsButtonRect())) {
            FitToAlerts();
            return true;
        }

        const bool uk = PointInRect(x, y, BuildMapDisplayUkButtonRect());
        if (uk || PointInRect(x, y, BuildMapDisplayWorldButtonRect())) {
            const bool showWorld = !uk;
            if (m_displayWorldMap != showWorld) {
                if (m_onMapDisplayMode)
                    m_onMapDisplayMode(showWorld);
                else
                    SetDisplayWorldMap(showWorld);
            }
            Invalidate();
            return true;
        }

        return false;
    }

    bool HandleNotePointerDown(int x, int y)
    {
        if (!m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return false;

        if (m_noteEditorMode != NoteEditorMode::None) {
            const D2D1_RECT_F editor = BuildNoteEditorRect(BuildViewState());
            const D2D1_RECT_F closeRect = BuildNoteCloseRect(editor);
            const D2D1_RECT_F saveRect = D2D1::RectF(editor.right - 156.0f, editor.bottom - 42.0f, editor.right - 84.0f, editor.bottom - 12.0f);
            const D2D1_RECT_F cancelRect = D2D1::RectF(editor.right - 78.0f, editor.bottom - 42.0f, editor.right - 12.0f, editor.bottom - 12.0f);
            if (PointInRect(x, y, closeRect)) {
                if (m_noteEditorMode == NoteEditorMode::Edit && m_noteEditorIndex < m_notes.size())
                    DeleteNoteAt(m_noteEditorIndex);
                else
                    CancelNoteEditor();
                return true;
            }
            if (PointInRect(x, y, saveRect)) {
                CommitNoteEditor();
                return true;
            }
            if (PointInRect(x, y, cancelRect)) {
                CancelNoteEditor();
                return true;
            }
            if (PointInRect(x, y, editor)) {
                SetFocus(m_hwnd);
                SetOverlayInputFocus(OverlayInputFocus::NoteEditor);
                return true;
            }
        }

        NoteHit hit = HitTestNote(x, y);
        if (hit.hit) {
            if (hit.close)
                DeleteNoteAt(hit.index);
            else
                StartEditNote(hit.index, hit.displayLongitude);
            return true;
        }

        return false;
    }

    PolygonPointHit HitTestEditablePolygonPoint(int x, int y) const
    {
        PolygonPointHit result;
        if (!m_polygonCaptureActive ||
            m_activeNotificationPolygonIndex >= m_notificationPolygons.size())
            return result;

        const GeoPolygon& polygon = m_notificationPolygons[m_activeNotificationPolygonIndex];
        const ViewState view = BuildViewState(32.0);
        constexpr float hitRadius = 12.0f;
        float bestDistance = hitRadius;
        for (size_t i = 0; i < polygon.points.size(); ++i) {
            const GeoPoint& point = polygon.points[i];
            if (!IsGeoPointInView(view, point.lat, point.lon))
                continue;
            D2D1_POINT_2F screen = GeoToScreen(view, point.lat, point.lon);
            float dx = screen.x - static_cast<float>(x);
            float dy = screen.y - static_cast<float>(y);
            float distance = std::sqrt(dx * dx + dy * dy);
            if (distance <= bestDistance) {
                bestDistance = distance;
                result.hit = true;
                result.polygonIndex = m_activeNotificationPolygonIndex;
                result.pointIndex = i;
            }
        }
        return result;
    }

    bool HandlePolygonPointPointerDown(int x, int y)
    {
        PolygonPointHit hit = HitTestEditablePolygonPoint(x, y);
        if (!hit.hit)
            return false;

        SetCapture(m_hwnd);
        m_draggingPolygonPoint = true;
        m_draggingPolygonIndex = hit.polygonIndex;
        m_draggingPolygonPointIndex = hit.pointIndex;
        m_mouseDown.x = x;
        m_mouseDown.y = y;
        m_lastMouse = m_mouseDown;
        m_dragging = true;
        return true;
    }

    static bool PointInGeoPolygon(double lat, double lon, const std::vector<GeoPoint>& points)
    {
        if (points.size() < 3)
            return false;

        bool inside = false;
        for (size_t i = 0, j = points.size() - 1; i < points.size(); j = i++) {
            const GeoPoint& a = points[i];
            const GeoPoint& b = points[j];
            const bool intersects = ((a.lat > lat) != (b.lat > lat)) &&
                (lon < (b.lon - a.lon) * (lat - a.lat) / ((b.lat - a.lat) == 0.0 ? 1e-12 : (b.lat - a.lat)) + a.lon);
            if (intersects)
                inside = !inside;
        }
        return inside;
    }

    bool HandlePolygonRightClick(int x, int y)
    {
        if (!m_polygonCaptureActive ||
            m_activeNotificationPolygonIndex >= m_notificationPolygons.size())
            return false;

        PolygonPointHit hit = HitTestEditablePolygonPoint(x, y);
        if (hit.hit) {
            if (hit.polygonIndex < m_notificationPolygons.size() &&
                hit.pointIndex < m_notificationPolygons[hit.polygonIndex].points.size())
            {
                m_notificationPolygons[hit.polygonIndex].points.erase(m_notificationPolygons[hit.polygonIndex].points.begin() + hit.pointIndex);
                if (m_onPolygonPointDelete)
                    m_onPolygonPointDelete(hit.polygonIndex, hit.pointIndex);
                Invalidate();
            }
            return true;
        }

        GeoPoint geo = ScreenToGeo(x, y);
        if (PointInGeoPolygon(geo.lat, geo.lon, m_notificationPolygons[m_activeNotificationPolygonIndex].points)) {
            m_notificationPolygons[m_activeNotificationPolygonIndex].points.clear();
            if (m_onPolygonClear)
                m_onPolygonClear(m_activeNotificationPolygonIndex);
            Invalidate();
            return true;
        }

        return false;
    }

    void OnMouseMove(int x, int y, UINT buttons)
    {
        const POINT oldHover = m_hoverPoint;
        const bool oldHoverOverlay = HitAnyOverlayInterface(oldHover.x, oldHover.y);
        m_hoverPoint = POINT{ x, y };

        if (!m_trackingMouseLeave) {
            TRACKMOUSEEVENT tme{};
            tme.cbSize = sizeof(tme);
            tme.dwFlags = TME_LEAVE;
            tme.hwndTrack = m_hwnd;
            if (TrackMouseEvent(&tme))
                m_trackingMouseLeave = true;
        }

        if (m_allIncidentsPointerDown) {
            const auto view = BuildViewState();
            if (m_allIncidents.PointerMove(view.width, view.height, x, y, m_overlayUi))
                Invalidate();
            return;
        }

        if (m_roadDepictionsPointerDown) {
            RECT client{};
            GetClientRect(m_hwnd, &client);
            if (m_roadDepictions.PointerMove(client.right, client.bottom, x, y))
                Invalidate();
            return;
        }

        if (m_draggingToolbarPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            POINT pt{ x, y };
            const int dx = pt.x - m_lastMouse.x;
            const int dy = pt.y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_toolbarPanelOffsetX += static_cast<float>(dx);
                m_toolbarPanelOffsetY += static_cast<float>(dy);
                ClampToolbarPanelOffsets(BuildViewState());
                m_lastMouse = pt;
                Invalidate();
            }
            return;
        }

        if (m_draggingCountdownPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            POINT pt{ x, y };
            const int dx = pt.x - m_lastMouse.x;
            const int dy = pt.y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_countdownPanelOffsetX += static_cast<float>(dx);
                m_countdownPanelOffsetY += static_cast<float>(dy);
                ClampCountdownPanelOffsets(BuildViewState());
                m_lastMouse = pt;
                Invalidate();
            }
            return;
        }

        if (m_draggingUsersPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            POINT pt{ x, y };
            const int dx = pt.x - m_lastMouse.x;
            const int dy = pt.y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_usersPanelOffsetX += static_cast<float>(dx);
                m_usersPanelOffsetY += static_cast<float>(dy);
                ClampUsersPanelOffsets(BuildViewState());
                m_lastMouse = pt;
                Invalidate();
            }
            return;
        }

        if (m_draggingPrivateChatPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            POINT pt{ x, y };
            const int dx = pt.x - m_lastMouse.x;
            const int dy = pt.y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_privateChatOffsetX += static_cast<float>(dx);
                m_privateChatOffsetY += static_cast<float>(dy);
                ClampPrivateChatPanelOffsets(BuildViewState());
                m_lastMouse = pt;
                Invalidate();
            }
            return;
        }

        if (m_draggingResponderChatPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            POINT pt{ x, y };
            const int dx = pt.x - m_lastMouse.x;
            const int dy = pt.y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_responderChatOffsetX += static_cast<float>(dx);
                m_responderChatOffsetY += static_cast<float>(dy);
                ClampResponderChatPanelOffsets(BuildViewState());
                m_lastMouse = pt;
                Invalidate();
            }
            return;
        }

        if (m_draggingFpsCounter && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            const int dx = x - m_lastMouse.x;
            const int dy = y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_fpsCounterOffsetX += static_cast<float>(dx);
                m_fpsCounterOffsetY += static_cast<float>(dy);
                ClampFpsCounterOffsets(BuildViewState());
                m_lastMouse = POINT{ x, y };
                Invalidate();
            }
            return;
        }

        if (m_draggingCommsIndicator && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            const int dx = x - m_lastMouse.x;
            const int dy = y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_commsIndicatorOffsetX += static_cast<float>(dx);
                m_commsIndicatorOffsetY += static_cast<float>(dy);
                ClampCommsIndicatorOffsets(BuildViewState());
                m_lastMouse = POINT{ x, y };
                Invalidate();
            }
            return;
        }

        if (m_draggingRoadIncidentPanelScrollbar && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            SetRoadIncidentScrollFromThumbY(
                static_cast<float>(y), m_roadIncidentScrollbarDragOffset, false);
            return;
        }

        if (m_draggingRoadIncidentDetailsScrollbar && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            SetRoadIncidentScrollFromThumbY(
                static_cast<float>(y), m_roadIncidentDetailsScrollbarDragOffset, true);
            return;
        }

        if (m_draggingRoadIncidentPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            const int dx = x - m_lastMouse.x;
            const int dy = y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_roadIncidentPanelOffsetX += static_cast<float>(dx);
                m_roadIncidentPanelOffsetY += static_cast<float>(dy);
                ClampRoadIncidentPanelOffsets(BuildViewState());
                m_lastMouse = POINT{ x, y };
                Invalidate();
            }
            return;
        }

        if (m_draggingNotificationHistoryPanel && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            const int dx = x - m_lastMouse.x;
            const int dy = y - m_lastMouse.y;
            if (dx != 0 || dy != 0) {
                m_notificationHistoryOffsetX += static_cast<float>(dx);
                m_notificationHistoryOffsetY += static_cast<float>(dy);
                ClampNotificationHistoryPanelOffsets(BuildViewState());
                m_lastMouse = POINT{ x, y };
                Invalidate();
            }
            return;
        }

        if (m_draggingNotificationHistoryScrollbar && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            SetNotificationHistoryScrollFromThumbY(static_cast<float>(y), m_notificationHistoryScrollbarDragOffset);
            return;
        }

        if (m_draggingNotificationHistoryContent && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            const NotificationLayout layout = BuildNotificationLayout(BuildViewState());
            const float maxScroll = layout.hasHistory ? MaxNotificationHistoryScroll(layout.historyRect) : 0.0f;
            const float dy = static_cast<float>(y - m_lastMouse.y);
            if (dy != 0.0f && maxScroll > 0.0f) {
                m_notificationHistoryScroll = ClampValue(m_notificationHistoryScroll - dy, 0.0f, maxScroll);
                m_lastMouse = POINT{ x, y };
                Invalidate();
            }
            return;
        }

        if (m_draggingPolygonPoint && (buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            if (m_draggingPolygonIndex < m_notificationPolygons.size() &&
                m_draggingPolygonPointIndex < m_notificationPolygons[m_draggingPolygonIndex].points.size())
            {
                GeoPoint geo = ScreenToGeo(x, y);
                m_notificationPolygons[m_draggingPolygonIndex].points[m_draggingPolygonPointIndex] = geo;
                if (m_onPolygonPointMove)
                    m_onPolygonPointMove(m_draggingPolygonIndex, m_draggingPolygonPointIndex, geo.lat, geo.lon);
                Invalidate();
            }
            return;
        }

        const bool hoverOverlay = HitAnyOverlayInterface(x, y);
        if ((oldHoverOverlay || hoverOverlay) && (oldHover.x != x || oldHover.y != y))
            Invalidate();

        if (m_notificationUiMouseDown || hoverOverlay) {
            if (!m_hoveredAlertId.empty() || !m_hoveredEarthquakeId.empty() || !m_hoveredWeatherSystemId.empty() ||
                m_hoveredWeatherForecast ||
                !m_hoveredWeatherWarning.id.empty() || !m_hoveredFloodId.empty()) {
                m_hoveredAlertId.clear();
                m_hoveredEarthquakeId.clear();
                m_hoveredWeatherSystemId.clear();
                m_hoveredWeatherForecast.reset();
                m_hoveredWeatherWarning = {};
                m_hoveredFloodId.clear();
                Invalidate();
            }
            return;
        }

        auto forecast = (buttons & MK_LBUTTON) || m_selectedId.empty() || m_weatherSystems.empty()
            ? std::optional<WeatherForecastHit>{} : HitTestSelectedWeatherForecast(BuildViewState(), x, y);
        std::wstring hoveredId = forecast ? L"" : HitTestAlert(x, y);
        std::wstring hoveredEarthquakeId = !forecast && hoveredId.empty() ? HitTestEarthquake(x, y) : L"";
        std::wstring hoveredWeatherSystemId = !forecast && hoveredId.empty() && hoveredEarthquakeId.empty() ? HitTestWeatherSystem(x, y) : L"";
        WeatherWarningHit hoveredWeatherWarning =
            !forecast && hoveredId.empty() && hoveredEarthquakeId.empty() && hoveredWeatherSystemId.empty()
            ? HitTestWeatherWarning(x, y) : WeatherWarningHit{};
        std::wstring hoveredFloodId = !forecast && hoveredId.empty() && hoveredEarthquakeId.empty() &&
            hoveredWeatherSystemId.empty() && hoveredWeatherWarning.id.empty() ? HitTestFlood(x, y) : L"";
        if (hoveredId != m_hoveredAlertId ||
            hoveredEarthquakeId != m_hoveredEarthquakeId ||
            hoveredWeatherSystemId != m_hoveredWeatherSystemId ||
            forecast != m_hoveredWeatherForecast ||
            hoveredWeatherWarning != m_hoveredWeatherWarning ||
            hoveredFloodId != m_hoveredFloodId)
        {
            m_hoveredAlertId = std::move(hoveredId);
            m_hoveredEarthquakeId = std::move(hoveredEarthquakeId);
            m_hoveredWeatherSystemId = std::move(hoveredWeatherSystemId);
            m_hoveredWeatherForecast = forecast;
            m_hoveredWeatherWarning = std::move(hoveredWeatherWarning);
            m_hoveredFloodId = std::move(hoveredFloodId);
            Invalidate();
        }

        if ((buttons & MK_LBUTTON) && GetCapture() == m_hwnd) {
            POINT pt{ x, y };
            int dx = pt.x - m_lastMouse.x;
            int dy = pt.y - m_lastMouse.y;

            if (!m_dragging) {
                int adx = std::abs(pt.x - m_mouseDown.x);
                int ady = std::abs(pt.y - m_mouseDown.y);
                if (adx + ady > 3)
                    m_dragging = true;
            }

            if (m_dragging && (dx != 0 || dy != 0)) {
                m_interactivePan = true;
                m_wheelZoomActive = false;
                MoveCenterByPixels(-dx, -dy);
                m_lastMouse = pt;
                Invalidate();
            }
        }
    }

    void OnLeftButtonUp(int x, int y)
    {
        if (m_roadDepictionsPointerDown) {
            FinishRoadDepictionsPointer();
            if (GetCapture() == m_hwnd)
                ReleaseCapture();
            return;
        }
        if (m_allIncidentsPointerDown) {
            FinishAllIncidentsPointer();
            if (GetCapture() == m_hwnd)
                ReleaseCapture();
            return;
        }
        if (GetCapture() == m_hwnd)
            ReleaseCapture();

        if (m_draggingToolbarPanel) {
            m_draggingToolbarPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingCountdownPanel) {
            m_draggingCountdownPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingUsersPanel) {
            m_draggingUsersPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingPrivateChatPanel) {
            m_draggingPrivateChatPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingResponderChatPanel) {
            m_draggingResponderChatPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingFpsCounter || m_draggingCommsIndicator) {
            m_draggingFpsCounter = false;
            m_draggingCommsIndicator = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingRoadIncidentPanel) {
            m_draggingRoadIncidentPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingRoadIncidentPanelScrollbar || m_draggingRoadIncidentDetailsScrollbar) {
            m_draggingRoadIncidentPanelScrollbar = false;
            m_draggingRoadIncidentDetailsScrollbar = false;
            m_roadIncidentScrollbarDragOffset = 0.0f;
            m_roadIncidentDetailsScrollbarDragOffset = 0.0f;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            Invalidate();
            return;
        }

        if (m_draggingNotificationHistoryPanel) {
            m_draggingNotificationHistoryPanel = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return;
        }

        if (m_draggingNotificationHistoryScrollbar) {
            m_draggingNotificationHistoryScrollbar = false;
            m_notificationHistoryScrollbarDragOffset = 0.0f;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            Invalidate();
            return;
        }

        if (m_draggingNotificationHistoryContent) {
            m_draggingNotificationHistoryContent = false;
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            Invalidate();
            return;
        }

        if (m_draggingPolygonPoint) {
            m_draggingPolygonPoint = false;
            m_draggingPolygonIndex = static_cast<size_t>(-1);
            m_draggingPolygonPointIndex = static_cast<size_t>(-1);
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            Invalidate();
            return;
        }

        if (m_notificationUiMouseDown || HitAllIncidentsInterface(x, y) || HitRoadDepictionsInterface(x, y) || HitUsersPanelInterface(x, y) || HitPrivateChatInterface(x, y) || HitResponderChatInterface(x, y) || HitNotificationInterface(x, y) || HitNoteInterface(x, y)) {
            m_notificationUiMouseDown = false;
            m_dragging = false;
            m_interactivePan = false;
            KillTimer(m_hwnd, kInteractionIdleTimer);
            Invalidate();
            return;
        }

        if (!m_dragging) {
            if (m_polygonCaptureActive && m_onPolygonPoint) {
                GeoPoint geo = ScreenToGeo(x, y);
                m_onPolygonPoint(geo.lat, geo.lon);
                m_dragging = false;
                m_interactivePan = false;
                KillTimer(m_hwnd, kInteractionIdleTimer);
                Invalidate();
                return;
            }

            std::wstring id = HitTestAlert(x, y);
            if (!id.empty() && m_onSelect) {
                m_onSelect(id);
            }
            else if (m_onEventSelect) {
                WeatherWarningHit warningHit;
                id = HitTestEarthquake(x, y);
                if (!id.empty())
                    m_onEventSelect(L"earthquake", id);
                else if (!(id = HitTestWeatherSystem(x, y)).empty())
                    m_onEventSelect(L"weather_system", id);
                else if (!(warningHit = HitTestWeatherWarning(x, y)).id.empty()) {
                    m_onEventSelect(L"weather_warning", warningHit.id);
                    if (m_selectedId == warningHit.id)
                        m_selectedWeatherWarningAnchor = warningHit.areaAnchor;
                }
                else if (!(id = HitTestFlood(x, y)).empty())
                    m_onEventSelect(L"flood", id);
            }
        }

        m_dragging = false;
        m_interactivePan = false;
        KillTimer(m_hwnd, kInteractionIdleTimer);
        Invalidate();
    }

    void OnDoubleClick(int x, int y)
    {
        if (m_mapContextMenu) {
            HandleOverlayContextMenuPointerDown(x, y);
            return;
        }
        if (m_notificationContextMenuVisible) {
            HandleNotificationContextMenuPointerDown(x, y);
            return;
        }

        const OverlayPanelKind panel = TopOverlayPanelAt(x, y);
        if (panel != OverlayPanelKind::None) {
            BringOverlayPanelToFront(panel);
            if (panel == OverlayPanelKind::Notification)
                TryActivateNotificationHistoryItem(x, y);
            else if (panel == OverlayPanelKind::RoadIncidents) {
                const size_t roadIndex = RoadIncidentPanelIndexAtPoint(x, y);
                if (roadIndex < m_roadIncidentPanelAlerts.size() && m_onSelect)
                    m_onSelect(m_roadIncidentPanelAlerts[roadIndex].id);
            }
            else if (panel == OverlayPanelKind::Users) {
                size_t userIndex = static_cast<size_t>(-1);
                if (OnlineUserIndexAtPoint(x, y, userIndex)) {
                    const std::vector<UsersPanelEntry> entries = UsersPanelEntries();
                    if (userIndex < entries.size() && m_onUserAction)
                        m_onUserAction(entries[userIndex].user, L"private");
                }
            }
            return;
        }

        // A second click on the popup item must not replace the draft it just opened.
        if (m_noteEditorMode != NoteEditorMode::None || HitNoteInterface(x, y))
            return;

        GeoPoint geo = ScreenToGeo(x, y);
        StartDraftNoteAt(geo.lat, geo.lon);
    }

    void OnMouseWheel(int screenX, int screenY, short delta)
    {
        POINT pt{ screenX, screenY };
        ScreenToClient(m_hwnd, &pt);

        const OverlayPanelKind panel = TopOverlayPanelAt(pt.x, pt.y);
        if (panel != OverlayPanelKind::None) {
            BringOverlayPanelToFront(panel);
            if (panel == OverlayPanelKind::RoadIncidents) {
                const RoadIncidentPanelLayout roadLayout = BuildRoadIncidentPanelLayout(BuildViewState());
                if (roadLayout.hasPanel && PointInRect(pt.x, pt.y, roadLayout.listRect)) {
                    m_roadIncidentPanelScroll = ClampValue(
                        m_roadIncidentPanelScroll + (delta > 0 ? -94.0f : 94.0f),
                        0.0f, MaxRoadIncidentPanelScroll(roadLayout));
                    Invalidate();
                }
                else if (roadLayout.hasPanel && PointInRect(pt.x, pt.y, roadLayout.detailsRect)) {
                    m_roadIncidentDetailsScroll = ClampValue(
                        m_roadIncidentDetailsScroll + (delta > 0 ? -64.0f : 64.0f),
                        0.0f, MaxRoadIncidentDetailsScroll(roadLayout));
                    Invalidate();
                }
            }
            else if (panel == OverlayPanelKind::AllIncidents) {
                const auto view = BuildViewState();
                if (m_allIncidents.Scroll(view.width, view.height, pt.x, pt.y, delta, m_overlayUi))
                    Invalidate();
            }
            else if (panel == OverlayPanelKind::RoadDepictions) {
                RECT client{};
                GetClientRect(m_hwnd, &client);
                if (m_roadDepictions.Scroll(client.right, client.bottom, pt.x, pt.y, delta))
                    Invalidate();
            }
            else if (panel == OverlayPanelKind::Notification) {
                TryScrollNotificationHistoryAt(pt.x, pt.y, delta);
            }
            return;
        }

        int newZoom = m_zoom + ((delta > 0) ? 1 : -1);
        newZoom = ClampValue(newZoom, kMinZoom, kMaxZoom);
        if (newZoom == m_zoom)
            return;

        GeoPoint geoUnderCursor = ScreenToGeo(pt.x, pt.y);

        m_interactivePan = true;
        m_wheelZoomActive = true;
        SetTimer(m_hwnd, kInteractionIdleTimer, kInteractionIdleMs, nullptr);

        m_zoom = newZoom;

        RECT rc{};
        GetClientRect(m_hwnd, &rc);

        LONG width = std::max<LONG>(1L, rc.right - rc.left);
        LONG height = std::max<LONG>(1L, rc.bottom - rc.top);

        WorldPoint target = GeoToWorld(geoUnderCursor.lat, geoUnderCursor.lon, m_zoom);
        WorldPoint newCenter;
        newCenter.x = target.x - (pt.x - width * 0.5);
        newCenter.y = target.y - (pt.y - height * 0.5);

        GeoPoint centerGeo = WorldToGeo(newCenter.x, newCenter.y, m_zoom);
        m_centerLat = centerGeo.lat;
        m_centerLon = centerGeo.lon;
        NormalizeCenter();
        Invalidate();
    }

    void ApplyMapColourBrushes()
    {
        if (!m_rt)
            return;
        const auto set = [&](ComPtr<ID2D1SolidColorBrush>& brush, const MapPaintColour& colour) {
            if (brush)
                brush->SetColor(colour.D2DColour());
            else
                m_rt->CreateSolidColorBrush(colour.D2DColour(), &brush);
        };
        set(m_placeholderBrush, m_mapColours.water);
        set(m_mapGridBrush, m_mapColours.grid);
        set(m_outlineFillBrush, m_mapColours.land);
        set(m_outlineStrokeBrush, m_mapColours.boundaries);
        set(m_roadBrush, m_mapColours.roads);
        set(m_roadCasingBrush, m_mapColours.roadOutline);
        set(m_areaLabelBrush, m_mapColours.placeMarker);
        set(m_areaLabelGlowBrush, m_mapColours.PlaceGlow());
        set(m_areaLabelBackgroundBrush, m_mapColours.placeLabel);
        set(m_areaLabelTextBrush, m_mapColours.placeText);
    }

    void EnsureDeviceResources()
    {
        if (m_rt)
            return;

        if (!g_d2dFactory)
            return;

        RECT rc{};
        GetClientRect(m_hwnd, &rc);

        UINT width = static_cast<UINT>(std::max<LONG>(1L, rc.right - rc.left));
        UINT height = static_cast<UINT>(std::max<LONG>(1L, rc.bottom - rc.top));

        D2D1_RENDER_TARGET_PROPERTIES rtProps = D2D1::RenderTargetProperties();
        D2D1_HWND_RENDER_TARGET_PROPERTIES hwndProps = D2D1::HwndRenderTargetProperties(
            m_hwnd,
            D2D1::SizeU(width, height));

        ComPtr<ID2D1HwndRenderTarget> hwndRt;
        if (FAILED(g_d2dFactory->CreateHwndRenderTarget(rtProps, hwndProps, &hwndRt)))
            return;

        m_hwndRt = hwndRt;
        hwndRt.As(&m_rt);

        // Keep Direct2D drawing units aligned with Win32 mouse/client coordinates.
        // Otherwise high-DPI scaling can make ScreenToGeo and GeoToScreen disagree,
        // which places newly-created notes away from the double-clicked map point.
        m_hwndRt->SetDpi(96.0f, 96.0f);

        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.85f, 0.10f, 0.10f, 0.95f), &m_severeBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.95f, 0.62f, 0.18f, 0.95f), &m_moderateBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.15f, 0.52f, 0.90f, 0.95f), &m_minorBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.10f, 0.72f, 1.0f, 0.95f), &m_privateUnreadBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.10f, 0.72f, 1.0f, 0.16f), &m_privateUnreadFillBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.20f, 0.70f, 0.55f, 0.95f), &m_unknownBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(1.0f, 0.92f, 0.2f, 0.55f), &m_selectedBrush);
        ApplyMapColourBrushes();
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.35f, 0.35f, 0.35f), &m_borderBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.05f, 0.10f, 0.18f, 0.72f), &m_panelBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(1.0f, 1.0f, 1.0f, 0.90f), &m_textBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.40f, 0.20f, 0.95f, 0.95f), &m_noteBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.78f, 0.58f, 1.0f, 1.0f), &m_exclusionBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.78f, 0.58f, 1.0f, 0.55f), &m_weatherWarningExclusionBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.22f, 0.24f, 0.27f, 0.96f), &m_laneTileBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.00f, 0.42f, 0.78f, 0.18f), &m_polygonFillBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.00f, 0.30f, 0.68f, 0.88f), &m_polygonStrokeBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.98f, 0.68f, 0.10f, 0.22f), &m_draftFillBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.88f, 0.42f, 0.02f, 0.95f), &m_draftStrokeBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.70f, 0.10f, 0.16f, 0.86f), &m_earthquakeBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.02f, 0.48f, 0.64f, 0.92f), &m_weatherSystemBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.02f, 0.06f, 0.09f, 0.68f), &m_forecastRingBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.98f, 0.80f, 0.10f, 0.96f), &m_weatherWarningBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.85f, 0.10f, 0.10f, 0.17f), &m_weatherWarningRedFillBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.95f, 0.62f, 0.18f, 0.18f), &m_weatherWarningAmberFillBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.98f, 0.80f, 0.10f, 0.18f), &m_weatherWarningYellowFillBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.05f, 0.42f, 0.84f, 0.94f), &m_floodBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.02f, 0.27f, 0.66f, 0.98f), &m_motorwayRoadLabelBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.02f, 0.38f, 0.21f, 0.98f), &m_primaryRoadLabelBrush);
        m_rt->CreateSolidColorBrush(D2D1::ColorF(0.16f, 0.21f, 0.25f, 0.98f), &m_otherRoadLabelBrush);
        if (!m_roadStrokeStyle)
            CreateRoundedRoadStrokeStyle(g_d2dFactory.Get(), m_roadStrokeStyle.GetAddressOf());
        if (!m_alertPinGeometry)
            m_alertPinGeometry = CreateAlertPinTailGeometry(AlertMarkerOuterRadius(false));
        if (!m_selectedAlertPinGeometry)
            m_selectedAlertPinGeometry = CreateAlertPinTailGeometry(AlertMarkerOuterRadius(true));
        if (!m_forecastErrorStrokeStyle) {
            D2D1_STROKE_STYLE_PROPERTIES strokeProps = D2D1::StrokeStyleProperties(
                D2D1_CAP_STYLE_FLAT,
                D2D1_CAP_STYLE_FLAT,
                D2D1_CAP_STYLE_ROUND,
                D2D1_LINE_JOIN_ROUND,
                10.0f,
                D2D1_DASH_STYLE_DASH,
                0.0f);
            g_d2dFactory->CreateStrokeStyle(&strokeProps, nullptr, 0, &m_forecastErrorStrokeStyle);
        }

        if (g_dwriteFactory && !m_noteTextFormat) {
            g_dwriteFactory->CreateTextFormat(
                L"Segoe UI",
                nullptr,
                DWRITE_FONT_WEIGHT_SEMI_BOLD,
                DWRITE_FONT_STYLE_NORMAL,
                DWRITE_FONT_STRETCH_NORMAL,
                13.0f,
                L"en-gb",
                &m_noteTextFormat);
            if (m_noteTextFormat) {
                m_noteTextFormat->SetWordWrapping(DWRITE_WORD_WRAPPING_WRAP);
                m_noteTextFormat->SetParagraphAlignment(DWRITE_PARAGRAPH_ALIGNMENT_NEAR);
            }
        }

        if (g_dwriteFactory && !m_compactMapLabelTextFormat) {
            g_dwriteFactory->CreateTextFormat(
                L"Segoe UI",
                nullptr,
                DWRITE_FONT_WEIGHT_SEMI_BOLD,
                DWRITE_FONT_STYLE_NORMAL,
                DWRITE_FONT_STRETCH_NORMAL,
                12.0f,
                L"en-gb",
                &m_compactMapLabelTextFormat);
            if (m_compactMapLabelTextFormat) {
                m_compactMapLabelTextFormat->SetWordWrapping(DWRITE_WORD_WRAPPING_NO_WRAP);
                m_compactMapLabelTextFormat->SetTextAlignment(DWRITE_TEXT_ALIGNMENT_CENTER);
                m_compactMapLabelTextFormat->SetParagraphAlignment(DWRITE_PARAGRAPH_ALIGNMENT_CENTER);
            }
        }

        if (g_dwriteFactory && !m_areaLabelTextFormat) {
            g_dwriteFactory->CreateTextFormat(
                L"Segoe UI",
                nullptr,
                DWRITE_FONT_WEIGHT_BOLD,
                DWRITE_FONT_STYLE_NORMAL,
                DWRITE_FONT_STRETCH_NORMAL,
                13.0f,
                L"en-gb",
                &m_areaLabelTextFormat);
            if (m_areaLabelTextFormat) {
                m_areaLabelTextFormat->SetWordWrapping(DWRITE_WORD_WRAPPING_NO_WRAP);
                m_areaLabelTextFormat->SetTextAlignment(DWRITE_TEXT_ALIGNMENT_CENTER);
                m_areaLabelTextFormat->SetParagraphAlignment(DWRITE_PARAGRAPH_ALIGNMENT_CENTER);
            }
        }
    }

    void DiscardDeviceResources()
    {
        {
            std::lock_guard<std::mutex> cacheLock(m_tileMutex);
            for (const auto& [key, entry] : m_tiles) {
                std::lock_guard<std::mutex> tileLock(entry->mutex);
                entry->bitmap.Reset();
            }
        }
        m_selectedBrush.Reset();
        m_unknownBrush.Reset();
        m_minorBrush.Reset();
        m_privateUnreadBrush.Reset();
        m_privateUnreadFillBrush.Reset();
        m_moderateBrush.Reset();
        m_severeBrush.Reset();
        m_placeholderBrush.Reset();
        m_mapGridBrush.Reset();
        m_borderBrush.Reset();
        m_rt.Reset();
        m_hwndRt.Reset();
        m_outlineFillBrush.Reset();
        m_outlineStrokeBrush.Reset();
        m_panelBrush.Reset();
        m_textBrush.Reset();
        m_noteBrush.Reset();
        m_exclusionBrush.Reset();
        m_weatherWarningExclusionBrush.Reset();
        m_laneTileBrush.Reset();
        m_polygonFillBrush.Reset();
        m_polygonStrokeBrush.Reset();
        m_draftFillBrush.Reset();
        m_draftStrokeBrush.Reset();
        m_earthquakeBrush.Reset();
        m_weatherSystemBrush.Reset();
        m_forecastRingBrush.Reset();
        m_weatherWarningBrush.Reset();
        m_weatherWarningRedFillBrush.Reset();
        m_weatherWarningAmberFillBrush.Reset();
        m_weatherWarningYellowFillBrush.Reset();
        m_weatherWarningExclusionLayer.Reset();
        m_floodBrush.Reset();
        m_roadBrush.Reset();
        m_roadCasingBrush.Reset();
        m_motorwayRoadLabelBrush.Reset();
        m_primaryRoadLabelBrush.Reset();
        m_otherRoadLabelBrush.Reset();
        m_areaLabelBrush.Reset();
        m_areaLabelGlowBrush.Reset();
        m_areaLabelBackgroundBrush.Reset();
        m_areaLabelTextBrush.Reset();
        m_roadStrokeStyle.Reset();
        m_forecastErrorStrokeStyle.Reset();
        m_laneBitmaps.clear();
        m_noteTextFormat.Reset();
        m_compactMapLabelTextFormat.Reset();
        m_areaLabelTextFormat.Reset();
        m_weatherWarningMarkers.clear();
        m_weatherWarningBadgeText.clear();
        m_cityLabelTextWidths.fill(0.0f);
        m_overlayUi.DiscardDeviceResources();
        ClearWeatherWarningTileCache();
        InvalidateSceneCache();
    }

    void ClearTileCache()
    {
        std::lock_guard<std::mutex> lk(m_tileMutex);
        m_tiles.clear();
    }

    void PruneRadarTiles()
    {
        std::lock_guard<std::mutex> lk(m_tileMutex);
        std::erase_if(m_tiles, [&](const auto& item) {
            const auto time = item.first.radarTime;
            return time != 0 && time != m_latestRadarTime && time != m_displayedRadarTime;
        });
    }

    void RequestRadarCatalog()
    {
        if (!m_hwnd || !m_showWeatherRadar || m_radarCatalogRequest)
            return;

        const auto result = std::make_shared<RadarCatalogRequest>();
        m_radarCatalogRequest = result;
        const HWND hwnd = m_hwnd;
        try {
            ScheduleMapTask([hwnd, result]() {
                try {
                    std::string catalog;
                    std::wstring error;
                    if (HttpGetTextWithTimeout(weather_radar::kCatalogUrl, catalog, error, 8000))
                        result->observedTime = weather_radar::LatestObservation(catalog, std::time(nullptr));
                }
                catch (...) {
                    // An unavailable or malformed catalog must not stop map refreshes.
                }
                result->ready.store(true, std::memory_order_release);
                if (!g_appQuitting.load() && IsWindow(hwnd))
                    PostMessageW(hwnd, WM_APP_RADAR_CATALOG_READY, 0, 0);
            });
        }
        catch (...) {
            m_radarCatalogRequest.reset();
            m_radarCatalogFailed = true;
        }
    }

    void AdoptRadarCatalog()
    {
        if (!m_radarCatalogRequest || !m_radarCatalogRequest->ready.load(std::memory_order_acquire))
            return;

        const auto time = m_radarCatalogRequest->observedTime;
        m_radarCatalogRequest.reset();
        m_radarCatalogFailed = time == 0;
        if (time > m_latestRadarTime) {
            m_latestRadarTime = time;
            PruneRadarTiles();
        }
        Invalidate();
    }

    static std::wstring BuildTileUrl(int z, int x, int y)
    {
        wchar_t buf[256]{};
        swprintf_s(buf, L"https://tile.openstreetmap.org/%d/%d/%d.png", z, x, y);
        return buf;
    }

    std::shared_ptr<TileEntry> GetOrCreateTile(const TileKey& key)
    {
        std::lock_guard<std::mutex> lk(m_tileMutex);
        auto& entry = m_tiles[key];
        if (!entry)
            entry = std::make_shared<TileEntry>();
        return entry;
    }

    std::shared_ptr<TileEntry> FindTile(const TileKey& key)
    {
        std::lock_guard<std::mutex> lk(m_tileMutex);
        auto it = m_tiles.find(key);
        if (it == m_tiles.end())
            return {};
        return it->second;
    }

    ComPtr<ID2D1Bitmap> GetCachedTileBitmap(const TileKey& key)
    {
        auto entry = FindTile(key);
        if (!entry)
            return {};

        std::lock_guard<std::mutex> lk(entry->mutex);
        entry->lastUsedMs = GetTickCount64();
        return entry->bitmap;
    }

    bool TryDrawFallbackTile(const TileKey& key, const D2D1_RECT_F& dest, float opacity = 1.0f)
    {
        if (!m_rt)
            return false;

        // When zooming out, the four child tiles from the previous zoom are
        // normally already resident. Composite them into the new parent tile so
        // the base map never flashes to a placeholder while its exact tile loads.
        const int maxZoom = key.radarTime ? weather_radar::kMaxNativeZoom : kMaxZoom;
        const int minZoom = key.radarTime ? 0 : kMinZoom;
        const auto interpolation = key.radarTime ? D2D1_BITMAP_INTERPOLATION_MODE_LINEAR :
            D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR;
        if (key.z < maxZoom) {
            const int childZ = key.z + 1;
            std::array<ComPtr<ID2D1Bitmap>, 4> childBitmaps;
            bool allChildrenReady = true;
            for (int childY = 0; childY < 2 && allChildrenReady; ++childY) {
                for (int childX = 0; childX < 2; ++childX) {
                    const TileKey childKey{
                        childZ,
                        key.x * 2 + childX,
                        key.y * 2 + childY,
                        key.radarTime
                    };
                    childBitmaps[static_cast<size_t>(childY * 2 + childX)] =
                        GetCachedTileBitmap(childKey);
                    if (!childBitmaps[static_cast<size_t>(childY * 2 + childX)]) {
                        allChildrenReady = false;
                        break;
                    }
                }
            }

            if (allChildrenReady) {
                const float midX = (dest.left + dest.right) * 0.5f;
                const float midY = (dest.top + dest.bottom) * 0.5f;
                const D2D1_RECT_F childDestinations[] = {
                    D2D1::RectF(dest.left, dest.top, midX, midY),
                    D2D1::RectF(midX, dest.top, dest.right, midY),
                    D2D1::RectF(dest.left, midY, midX, dest.bottom),
                    D2D1::RectF(midX, midY, dest.right, dest.bottom)
                };
                for (size_t i = 0; i < childBitmaps.size(); ++i) {
                    m_rt->DrawBitmap(
                        childBitmaps[i].Get(),
                        childDestinations[i],
                        opacity,
                        interpolation);
                }
                return true;
            }
        }

        if (key.z <= minZoom)
            return false;

        const int maxDelta = MinValue(kMaxFallbackTileZoomDelta, key.z - minZoom);
        for (int delta = 1; delta <= maxDelta; ++delta) {
            const int parentZ = key.z - delta;
            const int scale = 1 << delta;
            TileKey parentKey{ parentZ, key.x / scale, key.y / scale, key.radarTime };
            ComPtr<ID2D1Bitmap> parentBmp = GetCachedTileBitmap(parentKey);
            if (!parentBmp)
                continue;

            const int subX = key.x % scale;
            const int subY = key.y % scale;
            const float srcSize = 256.0f / static_cast<float>(scale);
            const D2D1_RECT_F src = D2D1::RectF(
                subX * srcSize,
                subY * srcSize,
                (subX + 1) * srcSize,
                (subY + 1) * srcSize);

            m_rt->DrawBitmap(parentBmp.Get(), dest, opacity, interpolation, src);
            return true;
        }

        return false;
    }

    void RequestTile(const TileKey& key)
    {
        auto entry = GetOrCreateTile(key);

        {
            std::lock_guard<std::mutex> lk(entry->mutex);
            const ULONGLONG now = GetTickCount64();

            if (entry->ready || entry->loading)
                return;

            // Throttle retries if a tile recently failed.
            if (entry->failed && (now - entry->lastAttemptMs) < 30000)
                return;
        }

        auto& downloads = key.radarTime ? g_activeRadarTileDownloads : g_activeTileDownloads;
        const int limit = key.radarTime ? kMaxConcurrentRadarTileDownloads : kMaxConcurrentTileDownloads;
        int active = downloads.load();
        while (active < limit) {
            if (downloads.compare_exchange_weak(active, active + 1))
                break;
        }
        if (active >= limit)
            return;

        {
            std::lock_guard<std::mutex> lk(entry->mutex);
            if (entry->ready || entry->loading) {
                --downloads;
                return;
            }

            entry->loading = true;
            entry->lastAttemptMs = GetTickCount64();
        }

        HWND hwnd = m_hwnd;

        ScheduleMapTask([hwnd, key, entry]() {
            std::vector<BYTE> bytes;
            std::wstring error;
            const bool ok = key.radarTime
                ? HttpGetBinary(weather_radar::TileUrl(key.radarTime, key.z, key.x, key.y), bytes, error, 512 * 1024, 8000)
                : HttpGetBinary(BuildTileUrl(key.z, key.x, key.y), bytes, error);

            {
                std::lock_guard<std::mutex> lk(entry->mutex);
                entry->loading = false;
                if (ok) {
                    entry->bytes = std::move(bytes);
                    entry->ready = true;
                    entry->failed = false;
                }
                else {
                    entry->failed = true;
                }
            }

            --(key.radarTime ? g_activeRadarTileDownloads : g_activeTileDownloads);

            if (hwnd && !g_appQuitting.load() && IsWindow(hwnd))
                PostMessageW(hwnd, WM_APP_TILE_READY, 0, 0);
            });
    }

    ComPtr<ID2D1Bitmap> CreateBitmapFromBytes(const std::vector<BYTE>& bytes, bool radarTile = false)
    {
        if (!m_rt || !g_wicFactory || bytes.empty())
            return {};

        ComPtr<IWICStream> stream;
        if (FAILED(g_wicFactory->CreateStream(&stream)))
            return {};

        if (FAILED(stream->InitializeFromMemory(
            const_cast<BYTE*>(bytes.data()),
            static_cast<DWORD>(bytes.size()))))
        {
            return {};
        }

        ComPtr<IWICBitmapDecoder> decoder;
        if (FAILED(g_wicFactory->CreateDecoderFromStream(
            stream.Get(),
            nullptr,
            WICDecodeMetadataCacheOnLoad,
            &decoder)))
        {
            return {};
        }

        ComPtr<IWICBitmapFrameDecode> frame;
        if (FAILED(decoder->GetFrame(0, &frame)))
            return {};

        ComPtr<IWICFormatConverter> converter;
        IWICBitmapSource* source = frame.Get();
        if (radarTile) {
            UINT width = 0, height = 0;
            if (FAILED(frame->GetSize(&width, &height)) || width != weather_radar::kTileSize ||
                height != weather_radar::kTileSize || FAILED(g_wicFactory->CreateFormatConverter(&converter)) ||
                FAILED(converter->Initialize(frame.Get(), GUID_WICPixelFormat32bppPBGRA, WICBitmapDitherTypeNone,
                    nullptr, 0.0, WICBitmapPaletteTypeCustom)))
            {
                return {};
            }
            source = converter.Get();
        }
        ComPtr<ID2D1Bitmap> bmp;
        if (FAILED(m_rt->CreateBitmapFromWicBitmap(source, nullptr, &bmp)))
            return {};

        return bmp;
    }

    void PruneTileCache()
    {
        std::lock_guard<std::mutex> lk(m_tileMutex);
        if (m_tiles.size() <= kMaxTileCacheEntries)
            return;

        std::vector<std::pair<TileKey, ULONGLONG>> candidates;
        candidates.reserve(m_tiles.size());

        for (const auto& item : m_tiles) {
            std::lock_guard<std::mutex> entryLock(item.second->mutex);
            if (!item.second->loading)
                candidates.push_back({ item.first, item.second->lastUsedMs });
        }

        if (candidates.empty())
            return;

        std::sort(candidates.begin(), candidates.end(), [](const auto& a, const auto& b) {
            return a.second < b.second;
            });

        const size_t removeCount = MinValue(candidates.size(), m_tiles.size() - kMaxTileCacheEntries);
        for (size_t i = 0; i < removeCount; ++i)
            m_tiles.erase(candidates[i].first);
    }

    ID2D1SolidColorBrush* BrushForSeverity(const std::wstring& severity)
    {
        std::wstring b = SeverityBucket(severity);
        if (b == L"severe") return m_severeBrush.Get();
        if (b == L"moderate") return m_moderateBrush.Get();
        if (b == L"minor") return m_minorBrush.Get();
        return m_unknownBrush.Get();
    }

    const TrafficAlert* FindAlertById(const std::wstring& id) const
    {
        if (id.empty())
            return nullptr;
        for (const TrafficAlert& alert : m_alerts) {
            if (alert.id == id)
                return &alert;
        }
        return nullptr;
    }

    static bool HasLaneClosureOverlay(const TrafficAlert& alert)
    {
        return alert.lanesClosed > 0 || alert.lanesTotal > 0 ||
            !alert.laneImageUrls.empty() || !alert.laneClosedStates.empty();
    }

    bool AnyPointInView(const ViewState& view, const std::vector<GeoPoint>& points) const
    {
        return AnyPointInViewStatic(view, points);
    }

    void DrawPolygonPath(
        const ViewState& view,
        const std::vector<GeoPoint>& points,
        bool closed,
        ID2D1Brush* fill,
        ID2D1Brush* stroke,
        float strokeWidth)
    {
        if (!m_rt || !g_d2dFactory || points.size() < 2 || !AnyPointInView(view, points))
            return;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(g_d2dFactory->CreatePathGeometry(&geom)))
            return;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return;

        D2D1_FIGURE_BEGIN begin = closed && points.size() >= 3 ? D2D1_FIGURE_BEGIN_FILLED : D2D1_FIGURE_BEGIN_HOLLOW;
        sink->BeginFigure(GeoToScreen(view, points[0].lat, points[0].lon), begin);
        for (size_t i = 1; i < points.size(); ++i)
            sink->AddLine(GeoToScreen(view, points[i].lat, points[i].lon));
        sink->EndFigure(closed && points.size() >= 3 ? D2D1_FIGURE_END_CLOSED : D2D1_FIGURE_END_OPEN);

        if (FAILED(sink->Close()))
            return;

        if (closed && points.size() >= 3 && fill)
            m_rt->FillGeometry(geom.Get(), fill);
        if (stroke)
            m_rt->DrawGeometry(geom.Get(), stroke, strokeWidth);

        for (const GeoPoint& pt : points) {
            D2D1_POINT_2F p = GeoToScreen(view, pt.lat, pt.lon);
            m_rt->FillEllipse(D2D1::Ellipse(p, 3.5f, 3.5f), stroke);
        }
    }

    void DrawNotificationPolygons(const ViewState& view)
    {
        if (!m_showNotificationPolygons && !m_polygonCaptureActive)
            return;

        for (size_t i = 0; i < m_notificationPolygons.size(); ++i) {
            const bool active = m_polygonCaptureActive && i == m_activeNotificationPolygonIndex;
            if (!m_showNotificationPolygons && !active)
                continue;
            const GeoPolygon& polygon = m_notificationPolygons[i];
            DrawPolygonPath(view, polygon.points, true, m_polygonFillBrush.Get(), active ? m_draftStrokeBrush.Get() : m_polygonStrokeBrush.Get(), active ? 3.0f : 2.0f);
            if (active) {
                for (const GeoPoint& point : polygon.points) {
                    D2D1_POINT_2F screen = GeoToScreen(view, point.lat, point.lon);
                    m_rt->FillEllipse(D2D1::Ellipse(screen, 7.0f, 7.0f), m_selectedBrush.Get());
                    m_rt->DrawEllipse(D2D1::Ellipse(screen, 7.0f, 7.0f), m_draftStrokeBrush.Get(), 2.0f);
                }
            }
        }

        DrawPolygonPath(view, m_draftPolygon, m_draftPolygon.size() >= 3, m_draftFillBrush.Get(), m_draftStrokeBrush.Get(), 2.0f);
    }

    std::wstring EarthquakeOverlayText(const EarthquakeEvent& event) const
    {
        wchar_t mag[32]{};
        swprintf_s(mag, L"M%.1f", event.magnitude);
        std::wstring text = mag;
        if (!event.place.empty()) {
            text += L" ";
            text += event.place;
        }
        return text;
    }

    static std::wstring EarthquakeRenderKey(const EarthquakeEvent& event)
    {
        if (!event.id.empty())
            return event.id;
        return event.place + L"|" + std::to_wstring(event.timeMs);
    }

    void DrawEarthquakeOverlayLabel(const ViewState& view, const EarthquakeEvent& event, D2D1_POINT_2F anchor, float radius, bool forceVisible = false)
    {
        if ((!m_showEarthquakeOverlayLabels && !forceVisible) || !m_noteTextFormat)
            return;

        std::wstring text = EarthquakeOverlayText(event);
        if (text.empty())
            return;

        DrawMeasuredBlipLabel(
            view,
            anchor,
            radius,
            text,
            m_earthquakeBrush.Get(),
            122.0f,
            320.0f);
    }

    void DrawEarthquakes(const ViewState& view)
    {
        if (!m_rt || m_earthquakes.empty())
            return;

        if (m_zoom <= 4 && m_earthquakes.size() > 800) {
            struct EarthquakeCell
            {
                D2D1_POINT_2F point{};
                double magnitude = 0.0;
                int count = 0;
                bool excluded = false;
            };

            const float cellSize = m_zoom <= 2 ? 18.0f : 12.0f;
            std::unordered_map<long long, EarthquakeCell> cells;
            cells.reserve(1024);
            const EarthquakeEvent* selectedEvent = nullptr;

            for (const EarthquakeEvent& event : m_earthquakes) {
                if (!event.hasLocation || !IsGeoPointInView(view, event.latitude, event.longitude))
                    continue;

                if (!m_selectedId.empty() && EarthquakeRenderKey(event) == m_selectedId)
                    selectedEvent = &event;

                D2D1_POINT_2F p = GeoToScreen(view, event.latitude, event.longitude);
                int cellX = static_cast<int>(std::floor(p.x / cellSize));
                int cellY = static_cast<int>(std::floor(p.y / cellSize));
                long long key = (static_cast<long long>(static_cast<unsigned int>(cellX)) << 32) ^
                    static_cast<unsigned int>(cellY);
                EarthquakeCell& cell = cells[key];
                ++cell.count;
                cell.excluded = cell.excluded || event.excluded;
                if (cell.count == 1 || event.magnitude > cell.magnitude) {
                    cell.point = p;
                    cell.magnitude = event.magnitude;
                }
            }

            for (const auto& item : cells) {
                const EarthquakeCell& cell = item.second;
                float radius = static_cast<float>(ClampValue(4.0 + cell.magnitude * 1.65 + std::log2(static_cast<double>(std::max(1, cell.count))) * 0.85, 5.0, 18.0));
                if (cell.excluded)
                    m_rt->DrawEllipse(D2D1::Ellipse(cell.point, radius + 4.0f, radius + 4.0f), m_exclusionBrush.Get(), 3.5f);
                m_rt->FillEllipse(D2D1::Ellipse(cell.point, radius, radius), m_earthquakeBrush.Get());
                m_rt->DrawEllipse(D2D1::Ellipse(cell.point, radius, radius), m_borderBrush.Get(), 1.15f);
            }
            if (selectedEvent) {
                D2D1_POINT_2F p = GeoToScreen(view, selectedEvent->latitude, selectedEvent->longitude);
                float radius = static_cast<float>(ClampValue(4.0 + selectedEvent->magnitude * 2.2, 5.0, 22.0));
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 8.0f, radius + 8.0f), m_selectedBrush.Get(), 4.0f);
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 13.0f, radius + 13.0f), m_selectedBrush.Get(), 1.6f);
                if (selectedEvent->excluded)
                    m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 4.0f, radius + 4.0f), m_exclusionBrush.Get(), 3.5f);
                m_rt->FillEllipse(D2D1::Ellipse(p, radius, radius), m_earthquakeBrush.Get());
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius, radius), m_selectedBrush.Get(), 2.4f);
                DrawEarthquakeOverlayLabel(view, *selectedEvent, p, radius, true);
            }
            return;
        }

        for (const EarthquakeEvent& event : m_earthquakes) {
            if (!event.hasLocation || !IsGeoPointInView(view, event.latitude, event.longitude))
                continue;

            D2D1_POINT_2F p = GeoToScreen(view, event.latitude, event.longitude);
            float radius = static_cast<float>(ClampValue(4.0 + event.magnitude * 2.2, 5.0, 22.0));
            const bool selected = !m_selectedId.empty() && EarthquakeRenderKey(event) == m_selectedId;
            if (selected) {
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 8.0f, radius + 8.0f), m_selectedBrush.Get(), 4.0f);
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 13.0f, radius + 13.0f), m_selectedBrush.Get(), 1.6f);
            }
            if (event.excluded)
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 4.0f, radius + 4.0f), m_exclusionBrush.Get(), 3.5f);
            m_rt->FillEllipse(D2D1::Ellipse(p, radius, radius), m_earthquakeBrush.Get());
            m_rt->DrawEllipse(D2D1::Ellipse(p, radius, radius), selected ? m_selectedBrush.Get() : m_borderBrush.Get(), selected ? 2.4f : 1.25f);
            DrawEarthquakeOverlayLabel(view, event, p, radius, selected || event.id == m_hoveredEarthquakeId);
        }
    }

    std::wstring WeatherSystemOverlayText(const WeatherSystemEvent& system) const
    {
        std::wstring text = system.name.empty() ? L"Weather system" : system.name;
        if (!system.category.empty()) {
            text += L" ";
            text += system.category;
        }
        if (system.windKnots > 0.0) {
            text += L" ";
            text += FormatKnotsAsMph(system.windKnots);
        }
        else if (!system.windText.empty()) {
            text += L" ";
            text += system.windText;
        }
        if (!system.basin.empty()) {
            text += L" - ";
            text += system.basin;
        }
        return text;
    }

    void DrawWeatherSystemOverlayLabel(const ViewState& view, const WeatherSystemEvent& system, D2D1_POINT_2F anchor, float radius, bool forceVisible = false)
    {
        if ((!m_showWeatherSystemOverlayLabels && !forceVisible) || !m_noteTextFormat)
            return;

        std::wstring text = WeatherSystemOverlayText(system);
        if (text.empty())
            return;

        DrawMeasuredBlipLabel(
            view,
            anchor,
            radius,
            text,
            m_weatherSystemBrush.Get(),
            150.0f,
            360.0f);
    }

    static std::wstring FormatKnotsAsMph(double knots)
    {
        const int mph = static_cast<int>(std::round(knots * 1.150779448));
        return std::to_wstring(mph) + L" mph";
    }

    ID2D1Brush* WeatherForecastBrush(const std::wstring& category) const
    {
        const int rank = WeatherSystemCategoryRank(category);
        if (rank >= 5)
            return m_severeBrush.Get();
        if (rank >= 3)
            return m_moderateBrush.Get();
        if (rank >= 2)
            return m_selectedBrush.Get();
        if (rank == 1)
            return m_unknownBrush.Get();
        return m_weatherSystemBrush.Get();
    }

    static bool SegmentIntersectsView(D2D1_POINT_2F a, D2D1_POINT_2F b, const ViewState& view, float margin = 80.0f)
    {
        D2D1_RECT_F segment = D2D1::RectF(
            MinValue(a.x, b.x) - margin,
            MinValue(a.y, b.y) - margin,
            MaxValue(a.x, b.x) + margin,
            MaxValue(a.y, b.y) + margin);
        D2D1_RECT_F screen = D2D1::RectF(-margin, -margin, static_cast<float>(view.width) + margin, static_cast<float>(view.height) + margin);
        return RectsIntersect(segment, screen);
    }

    float NauticalMilesToScreenRadius(const ViewState& view, double lat, double lon, double nm) const
    {
        if (nm <= 0.0)
            return 0.0f;

        const double latDelta = nm / 60.0;
        const double sampleLat = ClampValue(lat + latDelta, -kMaxMercatorLat, kMaxMercatorLat);
        const D2D1_POINT_2F center = GeoToScreen(view, lat, lon);
        D2D1_POINT_2F sample = GeoToScreen(view, sampleLat, lon);
        double pixels = std::abs(static_cast<double>(sample.y - center.y));

        if (pixels < 1.0) {
            const double cosLat = std::max(0.15, std::cos(lat * kPi / 180.0));
            const double lonDelta = nm / (60.0 * cosLat);
            sample = GeoToScreen(view, lat, lon + lonDelta);
            pixels = std::abs(static_cast<double>(sample.x - center.x));
        }

        return static_cast<float>(ClampValue(pixels, 4.0, 900.0));
    }

    void DrawWeatherSystemExclusionEnvelope(
        const ViewState& view,
        const WeatherSystemEvent& system,
        float currentRadius)
    {
        if (!m_rt || !g_d2dFactory || !m_exclusionBrush)
            return;

        struct EnvelopePoint
        {
            D2D1_POINT_2F center{};
            float radius = 0.0f;
        };
        std::vector<EnvelopePoint> rawPoints;
        rawPoints.reserve(system.forecastTrack.size() + 2);

        if (system.hasLocation) {
            rawPoints.push_back({
                GeoToScreen(view, system.latitude, system.longitude),
                currentRadius });
        }

        bool haveForecastTrack = false;
        for (const WeatherForecastPoint& point : system.forecastTrack) {
            if (!point.hasLocation)
                continue;

            haveForecastTrack = true;
            const D2D1_POINT_2F center = GeoToScreen(view, point.latitude, point.longitude);
            const float pointRadius = point.leadHours == 0 ? 5.0f : 4.0f;
            const float forecastRadius = point.errorRadiusNm > 0.0
                ? NauticalMilesToScreenRadius(view, point.latitude, point.longitude, point.errorRadiusNm)
                : pointRadius + 2.0f;
            rawPoints.push_back({ center, forecastRadius });
        }

        if (!haveForecastTrack && system.hasForecastLocation) {
            rawPoints.push_back({
                GeoToScreen(view, system.forecastLatitude, system.forecastLongitude),
                7.0f });
        }

        if (rawPoints.empty())
            return;

        float largestRadius = 0.0f;
        for (const EnvelopePoint& point : rawPoints)
            largestRadius = MaxValue(largestRadius, point.radius);
        const float envelopeGap = ClampValue(largestRadius * 0.12f, 6.0f, 24.0f);
        for (EnvelopePoint& point : rawPoints)
            point.radius += envelopeGap;

        std::vector<EnvelopePoint> points;
        points.reserve(rawPoints.size());
        for (size_t i = 0; i < rawPoints.size(); ++i) {
            bool contained = false;
            for (size_t j = 0; j < rawPoints.size(); ++j) {
                if (i == j)
                    continue;
                const float dx = rawPoints[i].center.x - rawPoints[j].center.x;
                const float dy = rawPoints[i].center.y - rawPoints[j].center.y;
                const float distance = std::sqrt(dx * dx + dy * dy);
                const bool strictlyLarger = rawPoints[j].radius > rawPoints[i].radius + 0.5f;
                const bool equivalentEarlierPoint =
                    std::abs(rawPoints[j].radius - rawPoints[i].radius) <= 0.5f &&
                    distance <= 0.5f &&
                    j < i;
                if (distance + rawPoints[i].radius <= rawPoints[j].radius + 0.5f &&
                    (strictlyLarger || equivalentEarlierPoint)) {
                    contained = true;
                    break;
                }
            }
            if (!contained)
                points.push_back(rawPoints[i]);
        }

        if (points.empty())
            return;

        if (points.size() == 1) {
            m_rt->DrawEllipse(
                D2D1::Ellipse(points.front().center, points.front().radius, points.front().radius),
                m_exclusionBrush.Get(),
                4.0f);
            return;
        }

        ComPtr<ID2D1PathGeometry> combined;
        auto unionGeometry = [&](ID2D1Geometry* shape) {
            if (!shape)
                return;

            if (!combined) {
                ComPtr<ID2D1PathGeometry> initial;
                if (FAILED(g_d2dFactory->CreatePathGeometry(&initial)))
                    return;
                ComPtr<ID2D1GeometrySink> initialSink;
                if (FAILED(initial->Open(&initialSink)))
                    return;
                const HRESULT simplifyResult = shape->Simplify(
                    D2D1_GEOMETRY_SIMPLIFICATION_OPTION_CUBICS_AND_LINES,
                    nullptr,
                    D2D1_DEFAULT_FLATTENING_TOLERANCE,
                    initialSink.Get());
                const HRESULT closeResult = initialSink->Close();
                if (SUCCEEDED(simplifyResult) && SUCCEEDED(closeResult))
                    combined = initial;
                return;
            }

            ComPtr<ID2D1PathGeometry> result;
            if (FAILED(g_d2dFactory->CreatePathGeometry(&result)))
                return;
            ComPtr<ID2D1GeometrySink> resultSink;
            if (FAILED(result->Open(&resultSink)))
                return;
            const HRESULT combineResult = combined->CombineWithGeometry(
                shape,
                D2D1_COMBINE_MODE_UNION,
                nullptr,
                D2D1_DEFAULT_FLATTENING_TOLERANCE,
                resultSink.Get());
            const HRESULT closeResult = resultSink->Close();
            if (SUCCEEDED(combineResult) && SUCCEEDED(closeResult))
                combined = result;
            };

        for (const EnvelopePoint& point : points) {
            ComPtr<ID2D1EllipseGeometry> circle;
            if (SUCCEEDED(g_d2dFactory->CreateEllipseGeometry(
                D2D1::Ellipse(point.center, point.radius, point.radius),
                &circle))) {
                unionGeometry(circle.Get());
            }
        }

        for (size_t i = 0; i + 1 < points.size(); ++i) {
            const EnvelopePoint& first = points[i];
            const EnvelopePoint& second = points[i + 1];
            const float dx = second.center.x - first.center.x;
            const float dy = second.center.y - first.center.y;
            const float length = std::sqrt(dx * dx + dy * dy);
            if (length < 0.001f)
                continue;

            const D2D1_POINT_2F direction = D2D1::Point2F(dx / length, dy / length);
            const D2D1_POINT_2F perpendicular = D2D1::Point2F(-direction.y, direction.x);
            const float radiusSlope = ClampValue(
                -(second.radius - first.radius) / length,
                -0.999f,
                0.999f);
            const float tangentScale = std::sqrt(
                MaxValue(0.0f, 1.0f - radiusSlope * radiusSlope));
            const D2D1_POINT_2F leftNormal = D2D1::Point2F(
                direction.x * radiusSlope + perpendicular.x * tangentScale,
                direction.y * radiusSlope + perpendicular.y * tangentScale);
            const D2D1_POINT_2F rightNormal = D2D1::Point2F(
                direction.x * radiusSlope - perpendicular.x * tangentScale,
                direction.y * radiusSlope - perpendicular.y * tangentScale);

            const D2D1_POINT_2F leftStart = D2D1::Point2F(
                first.center.x + leftNormal.x * first.radius,
                first.center.y + leftNormal.y * first.radius);
            const D2D1_POINT_2F leftEnd = D2D1::Point2F(
                second.center.x + leftNormal.x * second.radius,
                second.center.y + leftNormal.y * second.radius);
            const D2D1_POINT_2F rightEnd = D2D1::Point2F(
                second.center.x + rightNormal.x * second.radius,
                second.center.y + rightNormal.y * second.radius);
            const D2D1_POINT_2F rightStart = D2D1::Point2F(
                first.center.x + rightNormal.x * first.radius,
                first.center.y + rightNormal.y * first.radius);

            ComPtr<ID2D1PathGeometry> corridor;
            if (FAILED(g_d2dFactory->CreatePathGeometry(&corridor)))
                continue;
            ComPtr<ID2D1GeometrySink> corridorSink;
            if (FAILED(corridor->Open(&corridorSink)))
                continue;
            corridorSink->BeginFigure(leftStart, D2D1_FIGURE_BEGIN_FILLED);
            corridorSink->AddLine(leftEnd);
            corridorSink->AddLine(rightEnd);
            corridorSink->AddLine(rightStart);
            corridorSink->EndFigure(D2D1_FIGURE_END_CLOSED);
            if (FAILED(corridorSink->Close()))
                continue;
            unionGeometry(corridor.Get());
        }

        if (combined)
            m_rt->DrawGeometry(combined.Get(), m_exclusionBrush.Get(), 4.0f);
    }

    void DrawForecastArrow(D2D1_POINT_2F from, D2D1_POINT_2F to, ID2D1Brush* brush)
    {
        if (!m_rt || !brush)
            return;
        const float dx = to.x - from.x;
        const float dy = to.y - from.y;
        const float len = std::sqrt(dx * dx + dy * dy);
        if (len < 6.0f)
            return;

        const float ux = dx / len;
        const float uy = dy / len;
        const float px = -uy;
        const float py = ux;
        const float back = 22.0f;
        const float half = 10.0f;
        D2D1_POINT_2F left = D2D1::Point2F(to.x - ux * back + px * half, to.y - uy * back + py * half);
        D2D1_POINT_2F right = D2D1::Point2F(to.x - ux * back - px * half, to.y - uy * back - py * half);
        if (m_forecastRingBrush) {
            m_rt->DrawLine(to, left, m_forecastRingBrush.Get(), 4.0f);
            m_rt->DrawLine(to, right, m_forecastRingBrush.Get(), 4.0f);
        }
        m_rt->DrawLine(to, left, brush, 2.8f);
        m_rt->DrawLine(to, right, brush, 2.8f);
    }

    void DrawWeatherSystems(const ViewState& view)
    {
        if (!m_rt || m_weatherSystems.empty())
            return;

        for (const WeatherSystemEvent& system : m_weatherSystems) {
            const bool currentInView = system.hasLocation && IsGeoPointInView(view, system.latitude, system.longitude);
            bool anyForecastInView = false;
            for (const WeatherForecastPoint& point : system.forecastTrack) {
                if (point.hasLocation && IsGeoPointInView(view, point.latitude, point.longitude)) {
                    anyForecastInView = true;
                    break;
                }
            }
            if (!anyForecastInView && system.hasForecastLocation)
                anyForecastInView = IsGeoPointInView(view, system.forecastLatitude, system.forecastLongitude);
            if (!currentInView && !anyForecastInView)
                continue;

            D2D1_POINT_2F currentPoint{};
            const bool selected = !m_selectedId.empty() && system.id == m_selectedId;
            ID2D1Brush* currentBrush = WeatherForecastBrush(system.category);
            const float currentRadius = static_cast<float>(ClampValue(8.0 + system.windKnots * 0.08, 9.0, 22.0));
            bool haveCurrentPoint = false;
            if (system.hasLocation) {
                currentPoint = GeoToScreen(view, system.latitude, system.longitude);
                haveCurrentPoint = true;
            }
            if (system.excluded)
                DrawWeatherSystemExclusionEnvelope(view, system, currentRadius);

            D2D1_POINT_2F previous{};
            bool havePrevious = false;
            D2D1_POINT_2F lastSegmentStart{};
            D2D1_POINT_2F lastSegmentEnd{};
            ID2D1Brush* lastSegmentBrush = nullptr;
            bool haveLastSegment = false;
            for (const WeatherForecastPoint& point : system.forecastTrack) {
                if (!point.hasLocation)
                    continue;
                D2D1_POINT_2F forecast = GeoToScreen(view, point.latitude, point.longitude);
                ID2D1Brush* forecastBrush = WeatherForecastBrush(point.category);
                if (!havePrevious && haveCurrentPoint) {
                    const float dx = forecast.x - currentPoint.x;
                    const float dy = forecast.y - currentPoint.y;
                    if ((dx * dx + dy * dy) > 9.0f && SegmentIntersectsView(currentPoint, forecast, view)) {
                        ID2D1Brush* connectorBrush = forecastBrush ? forecastBrush : (currentBrush ? currentBrush : m_weatherSystemBrush.Get());
                        m_rt->DrawLine(currentPoint, forecast, connectorBrush, 2.1f);
                        lastSegmentStart = currentPoint;
                        lastSegmentEnd = forecast;
                        lastSegmentBrush = connectorBrush;
                        haveLastSegment = true;
                    }
                }
                if (havePrevious && SegmentIntersectsView(previous, forecast, view)) {
                    m_rt->DrawLine(previous, forecast, forecastBrush ? forecastBrush : m_weatherSystemBrush.Get(), 2.1f);
                    lastSegmentStart = previous;
                    lastSegmentEnd = forecast;
                    lastSegmentBrush = forecastBrush ? forecastBrush : m_weatherSystemBrush.Get();
                    haveLastSegment = true;
                }
                if (IsGeoPointInView(view, point.latitude, point.longitude)) {
                    if (point.errorRadiusNm > 0.0) {
                        const float errorRadius = NauticalMilesToScreenRadius(view, point.latitude, point.longitude, point.errorRadiusNm);
                        if (errorRadius >= 4.0f) {
                            m_rt->DrawEllipse(D2D1::Ellipse(forecast, errorRadius, errorRadius), m_forecastRingBrush ? m_forecastRingBrush.Get() : m_borderBrush.Get(), 3.2f, m_forecastErrorStrokeStyle.Get());
                            m_rt->DrawEllipse(D2D1::Ellipse(forecast, errorRadius, errorRadius), forecastBrush ? forecastBrush : m_weatherSystemBrush.Get(), 1.8f, m_forecastErrorStrokeStyle.Get());
                        }
                    }
                    const float pointRadius = point.leadHours == 0 ? 5.0f : 4.0f;
                    m_rt->FillEllipse(D2D1::Ellipse(forecast, pointRadius, pointRadius), forecastBrush ? forecastBrush : m_weatherSystemBrush.Get());
                    m_rt->DrawEllipse(D2D1::Ellipse(forecast, pointRadius + 1.5f, pointRadius + 1.5f), m_borderBrush.Get(), 0.9f);
                }
                previous = forecast;
                havePrevious = true;
            }
            if (haveLastSegment)
                DrawForecastArrow(lastSegmentStart, lastSegmentEnd, lastSegmentBrush);

            if (!havePrevious && currentInView && system.hasForecastLocation && IsGeoPointInView(view, system.forecastLatitude, system.forecastLongitude)) {
                D2D1_POINT_2F p = GeoToScreen(view, system.latitude, system.longitude);
                D2D1_POINT_2F forecast = GeoToScreen(view, system.forecastLatitude, system.forecastLongitude);
                ID2D1Brush* forecastBrush = WeatherForecastBrush(system.forecastCategory);
                m_rt->DrawLine(p, forecast, forecastBrush ? forecastBrush : m_weatherSystemBrush.Get(), 1.4f);
                m_rt->FillEllipse(D2D1::Ellipse(forecast, 4.5f, 4.5f), forecastBrush ? forecastBrush : m_weatherSystemBrush.Get());
                DrawForecastArrow(p, forecast, forecastBrush ? forecastBrush : m_weatherSystemBrush.Get());
            }

            if (!currentInView)
                continue;

            D2D1_POINT_2F p = currentPoint;
            const float radius = currentRadius;
            if (selected) {
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 9.0f, radius + 9.0f), m_selectedBrush.Get(), 4.0f);
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 14.0f, radius + 14.0f), m_selectedBrush.Get(), 1.6f);
            }
            m_rt->FillEllipse(D2D1::Ellipse(p, radius, radius), currentBrush ? currentBrush : m_weatherSystemBrush.Get());
            m_rt->DrawEllipse(D2D1::Ellipse(p, radius, radius), selected ? m_selectedBrush.Get() : m_borderBrush.Get(), selected ? 2.4f : 1.35f);
            m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 5.0f, radius + 5.0f), currentBrush ? currentBrush : m_weatherSystemBrush.Get(), 1.1f);

            DrawWeatherSystemOverlayLabel(view, system, p, radius, selected || system.id == m_hoveredWeatherSystemId);
        }
    }

    void DrawHoveredWeatherForecast(const ViewState& view)
    {
        if (!m_hoveredWeatherForecast || m_interactivePan || m_leftButtonDown)
            return;
        // Recheck the projected point when zooming or resizing with a stationary mouse.
        const auto hit = HitTestSelectedWeatherForecast(view, m_hoverPoint.x, m_hoverPoint.y);
        if (!hit)
            return;
        const auto& system = m_weatherSystems[hit->systemIndex];
        const auto* point = hit->trackIndex ? &system.forecastTrack[*hit->trackIndex] : nullptr;
        const auto& category = point ? point->category : system.forecastCategory;
        const auto& windText = point ? point->windText : system.forecastWindText;
        const double windKnots = point ? point->windKnots : system.forecastWindKnots;
        const double lat = point ? point->latitude : system.forecastLatitude;
        const double lon = point ? point->longitude : system.forecastLongitude;

        std::wstring text = system.name.empty() ? L"Weather system" : system.name;
        text += L" \u2014 Forecast";
        if (point) {
            text += L" +" + std::to_wstring(point->leadHours) + L" h";
            if (!point->timeText.empty())
                text += L"\n" + point->timeText;
        }
        const auto wind = windKnots > 0.0 ? FormatKnotsAsMph(windKnots) : windText;
        if (!category.empty() || !wind.empty()) {
            text += L"\n" + category;
            if (!category.empty() && !wind.empty())
                text += L" \u00b7 ";
            text += wind;
        }
        wchar_t coords[64]{};
        swprintf_s(coords, L"%.2f\u00b0, %.2f\u00b0", lat, lon);
        text += L"\n";
        text += coords;
        if (point && point->errorRadiusNm > 0.0) {
            wchar_t uncertainty[64]{};
            swprintf_s(uncertainty, L"\nUncertainty radius: %.0f nmi", point->errorRadiusNm);
            text += uncertainty;
        }

        const auto marker = GeoToScreen(view, lat, lon);
        auto* brush = WeatherForecastBrush(category);
        m_rt->DrawEllipse(D2D1::Ellipse(marker, 7.5f, 7.5f), m_textBrush.Get(), 1.4f);
        DrawMeasuredBlipLabel(view, marker, 7.5f, text, brush, 150.0f, 310.0f);
    }

    std::wstring WeatherWarningOverlayText(const WeatherWarningEvent& warning) const
    {
        std::wstring text = warning.colour.empty() ? L"Weather warning" : warning.colour + L" warning";
        if (!warning.type.empty()) {
            text += L" - ";
            text += warning.type;
        }
        if (!warning.validFrom.empty() || !warning.validTo.empty()) {
            text += L"\n";
            text += L"From ";
            text += warning.validFrom.empty() ? L"unknown" : warning.validFrom;
            text += L" to ";
            text += warning.validTo.empty() ? L"unknown" : warning.validTo;
        }
        if (!warning.area.empty()) {
            text += L"\n";
            text += warning.area;
        }
        else if (!warning.headline.empty()) {
            text += L"\n";
            text += warning.headline;
        }
        return text;
    }

    ID2D1SolidColorBrush* WeatherWarningBrush(const WeatherWarningEvent& warning) const
    {
        const std::wstring colour = ToLower(Trim(warning.colour));
        if (colour.find(L"red") != std::wstring::npos)
            return m_severeBrush.Get();
        if (colour.find(L"amber") != std::wstring::npos)
            return m_moderateBrush.Get();
        return m_weatherWarningBrush.Get();
    }

    ID2D1SolidColorBrush* WeatherWarningFillBrush(const WeatherWarningEvent& warning) const
    {
        const std::wstring colour = ToLower(Trim(warning.colour));
        if (colour.find(L"red") != std::wstring::npos)
            return m_weatherWarningRedFillBrush.Get();
        if (colour.find(L"amber") != std::wstring::npos)
            return m_weatherWarningAmberFillBrush.Get();
        return m_weatherWarningYellowFillBrush.Get();
    }

    void RebuildWeatherWarningTileSnapshots()
    {
        auto snapshots = std::make_shared<std::vector<WeatherWarningTileSnapshot>>();
        snapshots->reserve(m_weatherWarnings.size());
        m_weatherWarningTileCacheEligible = !m_weatherWarnings.empty();

        for (const WeatherWarningEvent& warning : m_weatherWarnings) {
            // Excluded warnings use an overlap-aware hatch and must remain on the
            // exact live geometry path. A single excluded warning keeps the whole
            // set live so compositing order and overlap ownership remain unchanged.
            if (warning.excluded) {
                m_weatherWarningTileCacheEligible = false;
                snapshots->clear();
                break;
            }
            auto colourClass = WeatherWarningColourClass::Yellow;
            const std::wstring colour = ToLower(Trim(warning.colour));
            if (colour.find(L"red") != std::wstring::npos)
                colourClass = WeatherWarningColourClass::Red;
            else if (colour.find(L"amber") != std::wstring::npos)
                colourClass = WeatherWarningColourClass::Amber;
            for (const auto& polygon : warning.polygons) {
                if (polygon.exterior.size() < 3)
                    continue;
                const auto& first = polygon.exterior.front();
                WeatherWarningTileSnapshot snapshot{ colourClass, polygon,
                    first.lat, first.lat, first.lon, first.lon };
                for (const auto& point : polygon.exterior) {
                    snapshot.minLat = std::min(snapshot.minLat, point.lat);
                    snapshot.maxLat = std::max(snapshot.maxLat, point.lat);
                    snapshot.minLon = std::min(snapshot.minLon, point.lon);
                    snapshot.maxLon = std::max(snapshot.maxLon, point.lon);
                }
                snapshots->push_back(std::move(snapshot));
            }
        }

        if (snapshots->empty())
            m_weatherWarningTileCacheEligible = false;
        m_weatherWarningTileSnapshots = std::move(snapshots);
    }

    bool CanUseWeatherWarningTileCache() const
    {
        return m_showWeatherWarningPolygons &&
            m_weatherWarningTileCacheEligible &&
            m_weatherWarningTileSnapshots &&
            !m_weatherWarningTileSnapshots->empty();
    }

    void DrawWeatherWarningOverlayLabel(
        const ViewState& view, const WeatherWarningEvent& warning, D2D1_POINT_2F anchor,
        float radius, bool forceVisible, const std::vector<D2D1_RECT_F>* avoid = nullptr)
    {
        if ((!m_showWeatherWarningOverlayLabels && !forceVisible) || !m_noteTextFormat)
            return;

        std::wstring text = WeatherWarningOverlayText(warning);
        if (text.empty())
            return;

        DrawMeasuredBlipLabel(
            view,
            anchor,
            radius,
            text,
            WeatherWarningBrush(warning),
            160.0f,
            380.0f,
            avoid);
    }

    void DrawWarningTriangle(
        D2D1_POINT_2F p,
        float radius,
        ID2D1Brush* fill,
        ID2D1Brush* stroke,
        float strokeWidth = 1.4f)
    {
        if (!m_rt || !g_d2dFactory)
            return;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(g_d2dFactory->CreatePathGeometry(&geom)))
            return;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return;

        sink->BeginFigure(D2D1::Point2F(p.x, p.y - radius), D2D1_FIGURE_BEGIN_FILLED);
        sink->AddLine(D2D1::Point2F(p.x + radius * 0.92f, p.y + radius * 0.68f));
        sink->AddLine(D2D1::Point2F(p.x - radius * 0.92f, p.y + radius * 0.68f));
        sink->EndFigure(D2D1_FIGURE_END_CLOSED);
        sink->Close();

        if (fill)
            m_rt->FillGeometry(geom.Get(), fill);
        if (stroke)
            m_rt->DrawGeometry(geom.Get(), stroke, strokeWidth);
        else if (fill)
            m_rt->DrawGeometry(geom.Get(), m_borderBrush.Get(), strokeWidth);
    }

    // Each polygon gets its own path. Interior rings cut holes in that path
    // without introducing any lines between separate areas of the warning.
    template<typename Project>
    static ComPtr<ID2D1PathGeometry> BuildWeatherWarningPolygonGeometry(
        ID2D1Factory* factory,
        const WeatherWarningPolygon& polygon,
        Project project,
        std::vector<D2D1_POINT_2F>& vertices,
        std::vector<size_t>* ringEnds = nullptr)
    {
        ComPtr<ID2D1PathGeometry> geometry;
        if (!factory || polygon.exterior.size() < 3 ||
            FAILED(factory->CreatePathGeometry(&geometry)))
        {
            return nullptr;
        }

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geometry->Open(&sink)))
            return nullptr;

        sink->SetFillMode(D2D1_FILL_MODE_ALTERNATE);
        const auto addRing = [&](const std::vector<GeoPoint>& ring) {
            if (ring.size() < 3)
                return;
            const size_t first = vertices.size();
            for (size_t i = 0; i < ring.size(); ++i)
                vertices.push_back(project(ring[i], i == 0));
            if (ringEnds)
                ringEnds->push_back(vertices.size());
            sink->BeginFigure(vertices[first], D2D1_FIGURE_BEGIN_FILLED);
            sink->AddLines(vertices.data() + first + 1, static_cast<UINT32>(ring.size() - 1));
            sink->EndFigure(D2D1_FIGURE_END_CLOSED);
        };
        addRing(polygon.exterior);
        for (const auto& ring : polygon.holes)
            addRing(ring);
        if (FAILED(sink->Close()))
            return nullptr;
        return geometry;
    }

    bool EnsureWeatherWarningGeometryCache()
    {
        if (m_weatherWarningGeometryCache.valid)
            return true;
        if (!g_d2dFactory)
            return false;

        WeatherWarningGeometryCache rebuilt;
        rebuilt.originWorld = GeoToWorld(54.5, -2.0, kMaxZoom);
        rebuilt.entries.reserve(m_weatherWarnings.size());

        const double baseWorldSize = std::ldexp(256.0, kMaxZoom);
        const double halfBaseWorld = baseWorldSize * 0.5;
        for (size_t warningIndex = 0; warningIndex < m_weatherWarnings.size(); ++warningIndex) {
            const auto& polygons = m_weatherWarnings[warningIndex].polygons;
            for (size_t areaIndex = 0; areaIndex < polygons.size(); ++areaIndex) {
                const auto& polygon = polygons[areaIndex];
                if (polygon.exterior.size() < 3)
                    continue;
                CachedWeatherWarningPolygon cached;
                cached.warningIndex = warningIndex;
                cached.areaIndex = areaIndex;
                cached.vertices.reserve(polygon.exterior.size());
                const double exteriorX =
                    GeoToWorld(polygon.exterior.front().lat, polygon.exterior.front().lon, kMaxZoom).x;
                double previousX = exteriorX;
                auto project = [&](const GeoPoint& point, bool firstInRing) {
                    WorldPoint world = GeoToWorld(point.lat, point.lon, kMaxZoom);
                    const double reference = firstInRing ? exteriorX : previousX;
                    while (world.x - reference > halfBaseWorld)
                        world.x -= baseWorldSize;
                    while (world.x - reference < -halfBaseWorld)
                        world.x += baseWorldSize;
                    previousX = world.x;
                    return D2D1::Point2F(
                        static_cast<float>(world.x - rebuilt.originWorld.x),
                        static_cast<float>(world.y - rebuilt.originWorld.y));
                };
                cached.geometry = BuildWeatherWarningPolygonGeometry(
                    g_d2dFactory.Get(), polygon, project, cached.vertices, &cached.ringEnds);
                if (cached.geometry && SUCCEEDED(cached.geometry->GetBounds(nullptr, &cached.localBounds)))
                    rebuilt.entries.push_back(std::move(cached));
            }
        }

        // Exclusion masks depend only on warning geometry and exclusion state.
        // Boolean-combine them once per data revision instead of once per paint.
        for (auto& cached : rebuilt.entries) {
            if (!m_weatherWarnings[cached.warningIndex].excluded)
                continue;

            cached.exclusionMask = cached.geometry;
            for (const auto& other : rebuilt.entries) {
                if (other.warningIndex == cached.warningIndex ||
                    !RectsIntersect(cached.localBounds, other.localBounds))
                    continue;

                ComPtr<ID2D1PathGeometry> result;
                if (FAILED(g_d2dFactory->CreatePathGeometry(&result)))
                    continue;
                ComPtr<ID2D1GeometrySink> resultSink;
                if (FAILED(result->Open(&resultSink)))
                    continue;

                const HRESULT combineResult = cached.exclusionMask->CombineWithGeometry(
                    other.geometry.Get(),
                    D2D1_COMBINE_MODE_EXCLUDE,
                    nullptr,
                    D2D1_DEFAULT_FLATTENING_TOLERANCE,
                    resultSink.Get());
                const HRESULT closeResult = resultSink->Close();
                if (SUCCEEDED(combineResult) && SUCCEEDED(closeResult))
                    cached.exclusionMask = result;
            }
            cached.exclusionMask->GetBounds(nullptr, &cached.exclusionBounds);
        }

        rebuilt.valid = true;
        m_weatherWarningGeometryCache = std::move(rebuilt);
        return true;
    }

    D2D1_MATRIX_3X2_F WeatherWarningGeometryTransform(const ViewState& view) const
    {
        const int zoomDelta = m_zoom - kMaxZoom;
        const double scale = std::ldexp(1.0, zoomDelta);
        const double worldSize = std::ldexp(256.0, m_zoom);
        double dx = std::ldexp(m_weatherWarningGeometryCache.originWorld.x, zoomDelta) -
            view.centerWorld.x;
        if (dx > worldSize * 0.5)
            dx -= worldSize;
        else if (dx < -worldSize * 0.5)
            dx += worldSize;
        const double dy = std::ldexp(m_weatherWarningGeometryCache.originWorld.y, zoomDelta) -
            view.centerWorld.y;
        return D2D1::Matrix3x2F(
            static_cast<float>(scale), 0.0f,
            0.0f, static_cast<float>(scale),
            static_cast<float>(dx + view.width * 0.5),
            static_cast<float>(dy + view.height * 0.5));
    }

    static D2D1_RECT_F TransformWeatherWarningBounds(
        const D2D1_RECT_F& localBounds,
        const D2D1_MATRIX_3X2_F& transform)
    {
        return D2D1::RectF(
            localBounds.left * transform._11 + transform._31,
            localBounds.top * transform._22 + transform._32,
            localBounds.right * transform._11 + transform._31,
            localBounds.bottom * transform._22 + transform._32);
    }

    static void DrawWeatherWarningVertices(
        ID2D1RenderTarget* rt,
        ID2D1Brush* brush,
        const std::vector<D2D1_POINT_2F>& vertices,
        const D2D1_MATRIX_3X2_F& transform,
        const D2D1_RECT_F& viewport)
    {
        // Keep the same fixed-pixel dots as the settled tile. A combined path
        // of overlapping arcs forces Direct2D to tessellate their intersections
        // on a cold zoom, even for dots well outside the viewport.
        constexpr float radius = 3.5f;
        for (const auto& vertex : vertices) {
            const auto point = D2D1::Point2F(
                vertex.x * transform._11 + transform._31,
                vertex.y * transform._22 + transform._32);
            if (point.x < viewport.left - radius || point.x > viewport.right + radius ||
                point.y < viewport.top - radius || point.y > viewport.bottom + radius)
                continue;
            rt->FillEllipse(D2D1::Ellipse(point, radius, radius), brush);
        }
    }

    static bool BuildClippedWeatherWarningPath(
        ID2D1Factory* factory,
        const CachedWeatherWarningPolygon& cached,
        const D2D1_MATRIX_3X2_F& transform,
        const D2D1_RECT_F& viewport,
        ComPtr<ID2D1PathGeometry>& geometry)
    {
        // Clip large shapes before tessellation. Padding puts the artificial
        // clipping edges outside both the visible outline and the vertex dots.
        constexpr float padding = 16.0f;
        const float limits[]{ viewport.left - padding, viewport.right + padding,
            viewport.top - padding, viewport.bottom + padding };
        ComPtr<ID2D1GeometrySink> sink;
        std::vector<D2D1_POINT_2F> ring;
        std::vector<D2D1_POINT_2F> clipped;
        size_t first = 0;
        for (size_t end : cached.ringEnds) {
            ring.clear();
            for (; first < end; ++first) {
                const auto& v = cached.vertices[first];
                ring.push_back({ v.x * transform._11 + transform._31, v.y * transform._22 + transform._32 });
            }
            for (int edge = 0; edge < 4 && ring.size() >= 3; ++edge) {
                const auto distance = [&](D2D1_POINT_2F p) {
                    const float axis = edge < 2 ? p.x : p.y;
                    return edge % 2 == 0 ? axis - limits[edge] : limits[edge] - axis;
                };
                clipped.clear();
                auto previous = ring.back();
                float previousDistance = distance(previous);
                for (const auto& point : ring) {
                    const float pointDistance = distance(point);
                    if ((previousDistance >= 0.0f) != (pointDistance >= 0.0f)) {
                        const float t = previousDistance / (previousDistance - pointDistance);
                        clipped.push_back(edge < 2
                            ? D2D1::Point2F(limits[edge], previous.y + t * (point.y - previous.y))
                            : D2D1::Point2F(previous.x + t * (point.x - previous.x), limits[edge]));
                    }
                    if (pointDistance >= 0.0f)
                        clipped.push_back(point);
                    previous = point;
                    previousDistance = pointDistance;
                }
                ring.swap(clipped);
            }
            if (ring.size() < 3)
                continue;
            if (!sink) {
                if (FAILED(factory->CreatePathGeometry(&geometry)) || FAILED(geometry->Open(&sink)))
                    return false;
                sink->SetFillMode(D2D1_FILL_MODE_ALTERNATE);
            }
            sink->BeginFigure(ring.front(), D2D1_FIGURE_BEGIN_FILLED);
            sink->AddLines(ring.data() + 1, static_cast<UINT32>(ring.size() - 1));
            sink->EndFigure(D2D1_FIGURE_END_CLOSED);
        }
        return !sink || SUCCEEDED(sink->Close());
    }

    static void DrawPreparedWeatherWarningPath(
        ID2D1RenderTarget* rt,
        ID2D1Factory* factory,
        const CachedWeatherWarningPolygon& cached,
        const D2D1_MATRIX_3X2_F& transform,
        ID2D1Brush* fill,
        ID2D1Brush* stroke,
        float strokeWidth,
        const D2D1_RECT_F& viewport,
        bool drawVertices = true)
    {
        ID2D1PathGeometry* geometry = cached.geometry.Get();
        if (!rt || !factory || !geometry)
            return;

        const auto bounds = TransformWeatherWarningBounds(cached.localBounds, transform);
        const bool large = bounds.right - bounds.left > (viewport.right - viewport.left) * 2.0f ||
            bounds.bottom - bounds.top > (viewport.bottom - viewport.top) * 2.0f;
        ComPtr<ID2D1PathGeometry> clipped;
        if (large && BuildClippedWeatherWarningPath(factory, cached, transform, viewport, clipped)) {
            if (clipped && fill)
                rt->FillGeometry(clipped.Get(), fill);
            if (clipped && stroke)
                rt->DrawGeometry(clipped.Get(), stroke, strokeWidth);
        }
        else {
            D2D1_MATRIX_3X2_F oldTransform{};
            rt->GetTransform(&oldTransform);
            rt->SetTransform(transform);
            const float scale = MaxValue(std::abs(transform._11), 0.000001f);
            if (fill)
                rt->FillGeometry(geometry, fill);
            if (stroke)
                rt->DrawGeometry(geometry, stroke, strokeWidth / scale);
            rt->SetTransform(oldTransform);
        }
        if (stroke && drawVertices)
            DrawWeatherWarningVertices(rt, stroke, cached.vertices, transform, viewport);
    }

    void DrawCachedWeatherWarningPath(
        const CachedWeatherWarningPolygon& cached,
        const D2D1_MATRIX_3X2_F& transform,
        ID2D1Brush* fill,
        ID2D1Brush* stroke,
        float strokeWidth,
        const D2D1_RECT_F& viewport,
        bool drawVertices = true)
    {
        DrawPreparedWeatherWarningPath(m_rt.Get(), g_d2dFactory.Get(), cached, transform,
            fill, stroke, strokeWidth, viewport, drawVertices);
    }

    bool DrawWeatherWarningExclusionHatch(
        const CachedWeatherWarningPolygon& cached,
        const D2D1_MATRIX_3X2_F& transform,
        const D2D1_RECT_F& viewport)
    {
        if (!m_rt || !m_weatherWarningExclusionBrush || !cached.exclusionMask)
            return false;

        const D2D1_RECT_F fullBounds = TransformWeatherWarningBounds(cached.exclusionBounds, transform);
        const D2D1_RECT_F bounds = D2D1::RectF(
            std::max(viewport.left, fullBounds.left),
            std::max(viewport.top, fullBounds.top),
            std::min(viewport.right, fullBounds.right),
            std::min(viewport.bottom, fullBounds.bottom));
        if (bounds.right <= bounds.left || bounds.bottom <= bounds.top)
            return false;

        if (!m_weatherWarningExclusionLayer &&
            FAILED(m_rt->CreateLayer(nullptr, &m_weatherWarningExclusionLayer)))
        {
            return false;
        }

        const D2D1_LAYER_PARAMETERS params = D2D1::LayerParameters(
            bounds,
            cached.exclusionMask.Get(),
            D2D1_ANTIALIAS_MODE_PER_PRIMITIVE,
            transform,
            1.0f,
            nullptr,
            D2D1_LAYER_OPTIONS_NONE);
        D2D1_MATRIX_3X2_F oldTransform{};
        m_rt->GetTransform(&oldTransform);
        m_rt->SetTransform(D2D1::IdentityMatrix());
        m_rt->PushLayer(params, m_weatherWarningExclusionLayer.Get());

        const float span = bounds.bottom - bounds.top;
        const float spacing = 30.0f;
        // Clip work to the view while keeping the original diagonal pattern.
        const float anchor = fullBounds.left + fullBounds.top;
        const float first = anchor +
            std::floor((bounds.left + bounds.top - anchor) / spacing) * spacing - bounds.bottom;
        for (float x = first; x <= bounds.right; x += spacing) {
            m_rt->DrawLine(
                D2D1::Point2F(x, bounds.bottom),
                D2D1::Point2F(x + span, bounds.top),
                m_weatherWarningExclusionBrush.Get(),
                1.5f);
        }
        m_rt->PopLayer();
        m_rt->SetTransform(oldTransform);
        return true;
    }

    void DrawWeatherWarningPolygonsAndExclusionHatches(
        const ViewState& view,
        bool basePolygonsCached = false)
    {
        if (!m_rt || m_weatherWarnings.empty() || !m_showWeatherWarningPolygons)
            return;
        double stageStartMs = MapPerformanceTimeMs();
        if (!EnsureWeatherWarningGeometryCache())
            return;
        TraceSlowPaintStage(L"WeatherWarningCache", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);

        const D2D1_MATRIX_3X2_F transform = WeatherWarningGeometryTransform(view);
        const auto viewport = D2D1::RectF(0.0f, 0.0f, static_cast<float>(view.width), static_cast<float>(view.height));
        const auto paddedViewport = D2D1::RectF(-8.0f, -8.0f, viewport.right + 8.0f, viewport.bottom + 8.0f);
        auto& entries = m_weatherWarningGeometryCache.entries;
        const auto visible = [&](const CachedWeatherWarningPolygon& cached) {
            // Unlike a vertex check, this also finds a polygon enclosing the viewport.
            return RectsIntersect(TransformWeatherWarningBounds(cached.localBounds, transform), paddedViewport);
        };

        if (basePolygonsCached) {
            // The tile already contains the ordinary fill, 1.3 px outline, and
            // vertex dots. Only the wider hover/selection emphasis is dynamic.
            for (auto& cached : entries) {
                const WeatherWarningEvent& warning = m_weatherWarnings[cached.warningIndex];
                const bool selected = !m_selectedId.empty() && warning.id == m_selectedId;
                const bool hovered = !warning.id.empty() && warning.id == m_hoveredWeatherWarning.id;
                if ((!selected && !hovered) || !visible(cached))
                    continue;

                DrawCachedWeatherWarningPath(
                    cached,
                    transform,
                    nullptr,
                    WeatherWarningBrush(warning),
                    selected ? 3.0f : 2.4f,
                    viewport,
                    false);
            }
            return;
        }

        stageStartMs = MapPerformanceTimeMs();
        for (auto& cached : entries) {
            if (!visible(cached))
                continue;

            const WeatherWarningEvent& warning = m_weatherWarnings[cached.warningIndex];
            const bool selected = !m_selectedId.empty() && warning.id == m_selectedId;
            ID2D1SolidColorBrush* warningBrush = WeatherWarningBrush(warning);
            DrawCachedWeatherWarningPath(
                cached,
                transform,
                WeatherWarningFillBrush(warning),
                warningBrush,
                selected ? 3.0f : (!warning.id.empty() && warning.id == m_hoveredWeatherWarning.id ? 2.4f : 1.3f),
                viewport);
        }
        TraceSlowPaintStage(L"WeatherWarningFillPass", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);

        stageStartMs = MapPerformanceTimeMs();
        bool drewExclusionHatch = false;
        for (const auto& cached : entries) {
            if (m_weatherWarnings[cached.warningIndex].excluded && visible(cached))
                drewExclusionHatch = DrawWeatherWarningExclusionHatch(cached, transform, viewport) || drewExclusionHatch;
        }
        TraceSlowPaintStage(L"WeatherWarningHatchPass", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);

        if (!drewExclusionHatch)
            return;

        // Restore crisp warning boundaries after hatch antialiasing touches an
        // overlap edge.
        stageStartMs = MapPerformanceTimeMs();
        for (auto& cached : entries) {
            if (!visible(cached))
                continue;

            const WeatherWarningEvent& warning = m_weatherWarnings[cached.warningIndex];
            const bool selected = !m_selectedId.empty() && warning.id == m_selectedId;
            const float warningStrokeWidth =
                selected ? 3.0f : (!warning.id.empty() && warning.id == m_hoveredWeatherWarning.id ? 2.4f : 1.3f);
            if (warning.excluded) {
                DrawCachedWeatherWarningPath(
                    cached,
                    transform,
                    nullptr,
                    m_weatherWarningExclusionBrush.Get(),
                    warningStrokeWidth + 7.0f,
                    viewport);
                DrawCachedWeatherWarningPath(
                    cached,
                    transform,
                    nullptr,
                    m_borderBrush.Get(),
                    warningStrokeWidth + 2.0f,
                    viewport);
            }
            DrawCachedWeatherWarningPath(
                cached,
                transform,
                nullptr,
                WeatherWarningBrush(warning),
                warningStrokeWidth,
                viewport);
        }
        TraceSlowPaintStage(L"WeatherWarningRestorePass", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
    }

    std::optional<D2D1_POINT_2F> VisibleWeatherWarningAreaCenter(
        const ViewState& view, size_t warningIndex, size_t areaIndex, const GeoPoint& anchor) const
    {
        const auto point = GeoToScreen(view, anchor.lat, anchor.lon);
        if (point.x >= 0.0f && point.x < view.width && point.y >= 0.0f && point.y < view.height)
            return point;

        // At close zoom, an area can fill the screen even when its supplied
        // point is off-screen. Try a few points in its visible bounds, without
        // rebuilding geometry or placing a marker in a hole.
        const auto& cache = m_weatherWarningGeometryCache;
        if (!cache.valid)
            return std::nullopt;
        const auto key = std::make_pair(warningIndex, areaIndex);
        const auto item = std::lower_bound(cache.entries.begin(), cache.entries.end(), key,
            [](const CachedWeatherWarningPolygon& area, const auto& indices) {
                return std::make_pair(area.warningIndex, area.areaIndex) < indices;
            });
        if (item == cache.entries.end() || item->warningIndex != warningIndex || item->areaIndex != areaIndex)
            return std::nullopt;

        const auto transform = WeatherWarningGeometryTransform(view);
        const auto bounds = TransformWeatherWarningBounds(item->localBounds, transform);
        const float left = MaxValue(0.0f, bounds.left);
        const float top = MaxValue(0.0f, bounds.top);
        const float width = MinValue(static_cast<float>(view.width), bounds.right) - left;
        const float height = MinValue(static_cast<float>(view.height), bounds.bottom) - top;
        if (width < 16.0f || height < 16.0f)
            return std::nullopt;
        constexpr D2D1_POINT_2F fractions[]{ { .5f, .5f }, { .25f, .25f }, { .75f, .75f },
            { .75f, .25f }, { .25f, .75f } };
        for (const auto& fraction : fractions) {
            const auto candidate = D2D1::Point2F(left + width * fraction.x, top + height * fraction.y);
            BOOL inside = FALSE;
            if (SUCCEEDED(item->geometry->FillContainsPoint(candidate, &transform, &inside)) && inside)
                return candidate;
        }
        return std::nullopt;
    }

    const WeatherWarningBadgeText& GetWeatherWarningBadgeText(size_t warningIndex, size_t areaCount)
    {
        auto& texts = m_weatherWarningBadgeText[warningIndex];
        auto [entry, added] = texts.try_emplace(areaCount);
        if (added) {
            const auto& warning = m_weatherWarnings[warningIndex];
            std::wstring colour = Trim(warning.colour);
            std::wstring type = Trim(warning.type);
            if (!colour.empty())
                colour.front() = static_cast<wchar_t>(std::towupper(colour.front()));
            if (!type.empty())
                type.front() = static_cast<wchar_t>(std::towupper(type.front()));
            auto& badge = entry->second;
            badge.text = colour.empty() ? type : type.empty() ? colour : colour + L" \u00b7 " + type;
            if (badge.text.empty())
                badge.text = L"Weather warning";
            if (areaCount > 1)
                badge.text += L" \u00b7 " + std::to_wstring(areaCount) + L" areas";
            badge.width = std::ceil(MeasureMapTextWidth(badge.text, m_compactMapLabelTextFormat.Get(), 4000.0f)) + 14.0f;
        }
        return entry->second;
    }

    static D2D1_RECT_F WeatherWarningMarkerBounds(const WeatherWarningMarkerPlacement& marker)
    {
        const float r = marker.radius + 3.0f;
        return D2D1::RectF(marker.center.x - r, marker.center.y - r, marker.center.x + r, marker.center.y + r);
    }

    D2D1_RECT_F BuildWeatherWarningBadgeRect(
        const ViewState& view, const WeatherWarningMarkerPlacement& marker, bool above)
    {
        constexpr float margin = 6.0f;
        constexpr float height = 22.0f;
        const float width = GetWeatherWarningBadgeText(marker.warningIndex, marker.areaCount).width;
        const float top = above ? marker.center.y - marker.radius - 2.0f - height
                                : marker.center.y + marker.radius * 0.68f + 2.0f;
        if (width + 2.0f * margin > view.width || top < margin || top + height > view.height - margin)
            return {};

        const float left = ClampValue(marker.center.x - width * 0.5f, margin, view.width - margin - width);
        return D2D1::RectF(left, top, left + width, top + height);
    }

    void LayoutWeatherWarningMarkers(const ViewState& view, const std::vector<D2D1_RECT_F>& occupiedLabels)
    {
        m_weatherWarningMarkers.clear();
        const bool showBadges = m_showWeatherWarningOverlayLabels && m_compactMapLabelTextFormat;
        if (showBadges)
            m_weatherWarningBadgeText.resize(m_weatherWarnings.size());

        for (size_t warningIndex = 0; warningIndex < m_weatherWarnings.size(); ++warningIndex) {
            const auto& warning = m_weatherWarnings[warningIndex];
            if (!m_showWeatherWarningPolygons || warning.areaAnchors.size() < 2) {
                if (warning.hasLocation && IsGeoPointInView(view, warning.latitude, warning.longitude)) {
                    m_weatherWarningMarkers.push_back({ warningIndex, std::nullopt,
                        GeoToScreen(view, warning.latitude, warning.longitude) });
                }
                continue;
            }

            const size_t first = m_weatherWarningMarkers.size();
            for (size_t areaIndex = 0; areaIndex < warning.areaAnchors.size(); ++areaIndex) {
                const auto& anchor = warning.areaAnchors[areaIndex];
                if (!anchor)
                    continue;
                if (const auto point = VisibleWeatherWarningAreaCenter(view, warningIndex, areaIndex, *anchor))
                    m_weatherWarningMarkers.push_back({ warningIndex, anchor, *point, 9.0f });
            }

            // Aggregate colliding areas of this warning only. Keep the first
            // anchor as the representative so hover doesn't move the badge.
            const auto preferredBadge = [&](const WeatherWarningMarkerPlacement& marker) {
                if (!showBadges)
                    return D2D1_RECT_F{};
                const auto above = BuildWeatherWarningBadgeRect(view, marker, true);
                return above.right > above.left ? above : BuildWeatherWarningBadgeRect(view, marker, false);
            };
            for (size_t i = first; i < m_weatherWarningMarkers.size();) {
                auto& marker = m_weatherWarningMarkers[i];
                const auto markerBounds = WeatherWarningMarkerBounds(marker);
                const auto badge = preferredBadge(marker);
                const auto after = m_weatherWarningMarkers.begin() + i + 1;
                auto collision = std::find_if(after, m_weatherWarningMarkers.end(), [&](const auto& other) {
                    const auto otherBounds = WeatherWarningMarkerBounds(other);
                    const auto otherBadge = preferredBadge(other);
                    return RectsIntersect(markerBounds, otherBounds) ||
                        (badge.right > badge.left && RectsIntersect(badge, otherBounds)) ||
                        (otherBadge.right > otherBadge.left && RectsIntersect(markerBounds, otherBadge)) ||
                        (badge.right > badge.left && otherBadge.right > otherBadge.left && RectsIntersect(badge, otherBadge));
                });
                if (collision == m_weatherWarningMarkers.end()) {
                    ++i;
                }
                else {
                    marker.areaCount += collision->areaCount;
                    m_weatherWarningMarkers.erase(collision);
                    i = first; // The count can widen the surviving badge.
                }
            }
        }

        if (!showBadges)
            return;
        for (auto& marker : m_weatherWarningMarkers) {
            if (!marker.areaAnchor)
                continue;
            for (bool above : { true, false }) {
                const auto candidate = BuildWeatherWarningBadgeRect(view, marker, above);
                if (candidate.right <= candidate.left ||
                    std::any_of(occupiedLabels.begin(), occupiedLabels.end(), [&](const auto& occupied) {
                        return RectsIntersect(candidate, occupied);
                    }))
                    continue;
                if (std::none_of(m_weatherWarningMarkers.begin(), m_weatherWarningMarkers.end(), [&](const auto& other) {
                    return &other != &marker && (RectsIntersect(candidate, WeatherWarningMarkerBounds(other)) ||
                        (other.HasBadge() && RectsIntersect(candidate, other.badge)));
                })) {
                    marker.badge = candidate;
                    break;
                }
            }
        }
    }

    void DrawWeatherWarningMarkers(const ViewState& view, const std::vector<D2D1_RECT_F>& occupiedLabels)
    {
        if (!m_rt)
            return;
        LayoutWeatherWarningMarkers(view, occupiedLabels);

        // Selection is by warning ID; a separate anchor chooses where its
        // one detail callout appears. Hover takes priority over a selection.
        const bool hasHover = !m_hoveredWeatherWarning.id.empty();
        const auto& detailId = hasHover ? m_hoveredWeatherWarning.id : m_selectedId;
        const auto& detailAnchor = hasHover ? m_hoveredWeatherWarning.areaAnchor : m_selectedWeatherWarningAnchor;
        const auto desired = detailAnchor ? GeoToScreen(view, detailAnchor->lat, detailAnchor->lon) : D2D1_POINT_2F{};
        const WeatherWarningMarkerPlacement* active = nullptr;
        float activeDistance = 0.0f;
        for (const auto& marker : m_weatherWarningMarkers) {
            const auto& warning = m_weatherWarnings[marker.warningIndex];
            const bool selected = !warning.id.empty() && warning.id == m_selectedId;
            const bool hovered = !warning.id.empty() && warning.id == m_hoveredWeatherWarning.id;
            ID2D1SolidColorBrush* warningBrush = WeatherWarningBrush(warning);
            const auto p = marker.center;
            const float radius = marker.radius;
            if (selected) {
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 9.0f, radius + 9.0f), m_selectedBrush.Get(), 4.0f);
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 14.0f, radius + 14.0f), m_selectedBrush.Get(), 1.6f);
            }
            if (warning.excluded)
                DrawWarningTriangle(p, radius + 3.0f, nullptr, m_exclusionBrush.Get(), 3.0f);
            DrawWarningTriangle(p, radius, warningBrush, selected ? m_selectedBrush.Get() : m_borderBrush.Get());
            const float scale = radius / 13.0f;
            m_rt->DrawLine(D2D1::Point2F(p.x, p.y - 5.0f * scale), D2D1::Point2F(p.x, p.y + 3.0f * scale), m_panelBrush.Get(), 2.4f * scale);
            m_rt->FillEllipse(D2D1::Ellipse(D2D1::Point2F(p.x, p.y + 7.0f * scale), 1.7f * scale, 1.7f * scale), m_panelBrush.Get());

            if (!marker.areaAnchor) {
                DrawWeatherWarningOverlayLabel(view, warning, p, radius, selected || hovered);
                continue;
            }
            if (marker.HasBadge()) {
                const auto& badge = GetWeatherWarningBadgeText(marker.warningIndex, marker.areaCount);
                const auto rounded = D2D1::RoundedRect(marker.badge, 6.0f, 6.0f);
                m_rt->FillRoundedRectangle(rounded, m_panelBrush.Get());
                m_rt->DrawRoundedRectangle(rounded, warningBrush, selected || hovered ? 1.8f : 1.0f);
                m_rt->DrawTextW(badge.text.c_str(), static_cast<UINT32>(badge.text.size()),
                    m_compactMapLabelTextFormat.Get(), marker.badge, m_textBrush.Get(), D2D1_DRAW_TEXT_OPTIONS_CLIP);
            }
            if (!detailId.empty() && warning.id == detailId) {
                const float dx = p.x - desired.x;
                const float dy = p.y - desired.y;
                const float distance = marker.areaAnchor == detailAnchor ? -1.0f :
                    detailAnchor ? dx * dx + dy * dy : 0.0f;
                if (!active || distance < activeDistance) {
                    active = &marker;
                    activeDistance = distance;
                }
            }
        }
        if (active) {
            std::vector<D2D1_RECT_F> avoid;
            avoid.reserve(m_weatherWarningMarkers.size() * 2);
            for (const auto& marker : m_weatherWarningMarkers) {
                avoid.push_back(WeatherWarningMarkerBounds(marker));
                if (marker.HasBadge())
                    avoid.push_back(marker.badge);
            }
            DrawWeatherWarningOverlayLabel(view, m_weatherWarnings[active->warningIndex],
                active->center, active->radius, true, &avoid);
        }
    }

    std::wstring FloodOverlayText(const FloodEvent& flood) const
    {
        std::wstring text = flood.severity.empty() ? L"Flood alert" : flood.severity;
        if (!flood.area.empty()) {
            text += L"\n";
            text += flood.area;
        }
        if (!flood.riverOrSea.empty()) {
            text += L"\n";
            text += flood.riverOrSea;
        }
        return text;
    }

    void DrawFloodOverlayLabel(const ViewState& view, const FloodEvent& flood, D2D1_POINT_2F anchor, float radius, bool forceVisible = false)
    {
        if ((!m_showFloodOverlayLabels && !forceVisible) || !m_noteTextFormat)
            return;

        std::wstring text = FloodOverlayText(flood);
        if (text.empty())
            return;

        DrawMeasuredBlipLabel(
            view,
            anchor,
            radius,
            text,
            flood.excluded ? m_exclusionBrush.Get() : m_floodBrush.Get(),
            150.0f,
            380.0f);
    }

    void DrawFloods(const ViewState& view)
    {
        if (!m_rt || m_floods.empty())
            return;

        for (const FloodEvent& flood : m_floods) {
            if (!flood.hasLocation || !IsGeoPointInView(view, flood.latitude, flood.longitude))
                continue;

            D2D1_POINT_2F p = GeoToScreen(view, flood.latitude, flood.longitude);
            const float radius = flood.severityLevel == 1 ? 12.5f : (flood.severityLevel == 2 ? 11.0f : 9.5f);
            const bool selected = !m_selectedId.empty() && flood.id == m_selectedId;
            ID2D1SolidColorBrush* floodBrush = flood.excluded ? m_exclusionBrush.Get() : m_floodBrush.Get();
            D2D1_ROUNDED_RECT diamond = D2D1::RoundedRect(
                D2D1::RectF(p.x - radius, p.y - radius, p.x + radius, p.y + radius),
                4.0f,
                4.0f);
            if (selected) {
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 9.0f, radius + 9.0f), m_selectedBrush.Get(), 4.0f);
                m_rt->DrawEllipse(D2D1::Ellipse(p, radius + 14.0f, radius + 14.0f), m_selectedBrush.Get(), 1.6f);
            }
            m_rt->FillRoundedRectangle(diamond, floodBrush);
            m_rt->DrawRoundedRectangle(diamond, selected ? m_selectedBrush.Get() : m_borderBrush.Get(), selected ? 2.4f : 1.35f);
            m_rt->DrawLine(D2D1::Point2F(p.x - radius * 0.50f, p.y + 1.0f), D2D1::Point2F(p.x - radius * 0.15f, p.y - 2.0f), m_textBrush.Get(), 1.6f);
            m_rt->DrawLine(D2D1::Point2F(p.x - radius * 0.15f, p.y - 2.0f), D2D1::Point2F(p.x + radius * 0.15f, p.y + 2.0f), m_textBrush.Get(), 1.6f);
            m_rt->DrawLine(D2D1::Point2F(p.x + radius * 0.15f, p.y + 2.0f), D2D1::Point2F(p.x + radius * 0.50f, p.y - 1.0f), m_textBrush.Get(), 1.6f);
            DrawFloodOverlayLabel(view, flood, p, radius, selected || flood.id == m_hoveredFloodId);
        }
    }

    ComPtr<ID2D1Bitmap> LoadCachedLaneBitmap(const std::wstring& url)
    {
        auto cached = m_laneBitmaps.find(url);
        if (cached != m_laneBitmaps.end())
            return cached->second;

        ComPtr<ID2D1Bitmap> bitmap;
        std::filesystem::path path = GetLaneImageCachePath(url);
        if (std::filesystem::exists(path)) {
            std::ifstream in(path, std::ios::binary);
            if (in) {
                std::vector<BYTE> bytes((std::istreambuf_iterator<char>(in)), std::istreambuf_iterator<char>());
                bitmap = CreateBitmapFromBytes(bytes);
            }
        }

        if (bitmap)
            m_laneBitmaps[url] = bitmap;
        return bitmap;
    }

    void DrawFallbackLaneIcon(float left, float top, float size, bool closed)
    {
        D2D1_ROUNDED_RECT tile = D2D1::RoundedRect(D2D1::RectF(left, top, left + size, top + size), 4.0f, 4.0f);
        m_rt->FillRoundedRectangle(tile, m_laneTileBrush.Get());
        m_rt->DrawRoundedRectangle(tile, m_borderBrush.Get(), 1.0f);

        const float cx = left + size * 0.5f;
        const float cy = top + size * 0.5f;
        if (closed) {
            m_rt->DrawLine(D2D1::Point2F(cx - 7.0f, cy - 7.0f), D2D1::Point2F(cx + 7.0f, cy + 7.0f), m_severeBrush.Get(), 3.0f);
            m_rt->DrawLine(D2D1::Point2F(cx + 7.0f, cy - 7.0f), D2D1::Point2F(cx - 7.0f, cy + 7.0f), m_severeBrush.Get(), 3.0f);
        }
        else {
            m_rt->DrawLine(D2D1::Point2F(cx, cy - 8.0f), D2D1::Point2F(cx, cy + 7.0f), m_textBrush.Get(), 3.0f);
            m_rt->DrawLine(D2D1::Point2F(cx, cy + 7.0f), D2D1::Point2F(cx - 6.0f, cy + 1.0f), m_textBrush.Get(), 3.0f);
            m_rt->DrawLine(D2D1::Point2F(cx, cy + 7.0f), D2D1::Point2F(cx + 6.0f, cy + 1.0f), m_textBrush.Get(), 3.0f);
        }
    }

    struct NotificationLayout
    {
        D2D1_RECT_F bannerRect{};
        D2D1_RECT_F historyRect{};
        D2D1_RECT_F historyCollapsedRect{};
        D2D1_RECT_F historyDragRect{};
        D2D1_RECT_F historyCollapsedDragRect{};
        D2D1_RECT_F historyToggleRect{};
        bool hasHistory = false;
        float historyProgress = 0.0f;
    };

    static bool PointInRect(int x, int y, const D2D1_RECT_F& rect)
    {
        return static_cast<float>(x) >= rect.left && static_cast<float>(x) <= rect.right &&
            static_cast<float>(y) >= rect.top && static_cast<float>(y) <= rect.bottom;
    }

    static bool RectsOverlap(const D2D1_RECT_F& a, const D2D1_RECT_F& b)
    {
        return a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
    }

    bool IsOverlayHot(const D2D1_RECT_F& rect) const
    {
        if (!PointInRect(m_hoverPoint.x, m_hoverPoint.y, rect))
            return false;
        return m_drawingOverlayPanel == OverlayPanelKind::None ||
            TopOverlayPanelAt(m_hoverPoint.x, m_hoverPoint.y) == m_drawingOverlayPanel;
    }

    bool IsOverlayPressed(const D2D1_RECT_F& rect) const
    {
        return m_leftButtonDown && IsOverlayHot(rect);
    }

    OverlayButton MakeOverlayButton(const std::wstring& text, const D2D1_RECT_F& rect, bool enabled = true) const
    {
        OverlayButton button;
        button.text = text;
        button.bounds = rect;
        button.enabled = enabled;
        button.hot = enabled && IsOverlayHot(rect);
        button.pressed = enabled && IsOverlayPressed(rect);
        return button;
    }

    bool HitAnyOverlayInterface(int x, int y) const
    {
        return HitOverlayContextMenu(x, y) ||
            HitFpsCounterInterface(x, y) ||
            HitCommsIndicatorInterface(x, y) ||
            HitRoadIncidentPanelInterface(x, y) ||
            HitAllIncidentsInterface(x, y) ||
            HitRoadDepictionsInterface(x, y) ||
            HitCountdownInterface(x, y) ||
            HitPrivateChatInterface(x, y) ||
            HitUsersPanelInterface(x, y) ||
            HitResponderChatInterface(x, y) ||
            HitNotificationInterface(x, y) ||
            HitNoteInterface(x, y);
    }

    bool HitOverlayPanel(OverlayPanelKind panel, int x, int y) const
    {
        switch (panel) {
        case OverlayPanelKind::MapControls:
            return m_showToolbarPanel && PointInRect(x, y, BuildToolbarPanelRect());
        case OverlayPanelKind::Countdown: return HitCountdownInterface(x, y);
        case OverlayPanelKind::RoadIncidents: return HitRoadIncidentPanelInterface(x, y);
        case OverlayPanelKind::AllIncidents: return HitAllIncidentsInterface(x, y);
        case OverlayPanelKind::RoadDepictions: return HitRoadDepictionsInterface(x, y);
        case OverlayPanelKind::Notification: return HitNotificationInterface(x, y);
        case OverlayPanelKind::Users: return HitUsersPanelInterface(x, y);
        case OverlayPanelKind::PrivateChat: return HitPrivateChatInterface(x, y);
        case OverlayPanelKind::ResponderChat: return HitResponderChatInterface(x, y);
        case OverlayPanelKind::Comms: return HitCommsIndicatorInterface(x, y);
        case OverlayPanelKind::Fps: return HitFpsCounterInterface(x, y);
        case OverlayPanelKind::NoteEditor:
            return m_noteEditorMode != NoteEditorMode::None &&
                PointInRect(x, y, BuildNoteEditorRect(BuildViewState()));
        }
        return false;
    }

    OverlayPanelKind TopOverlayPanelAt(int x, int y) const
    {
        for (auto it = m_overlayPanelOrder.rbegin(); it != m_overlayPanelOrder.rend(); ++it) {
            if (HitOverlayPanel(*it, x, y))
                return *it;
        }
        return OverlayPanelKind::None;
    }

    void BringOverlayPanelToFront(OverlayPanelKind panel)
    {
        if (panel == OverlayPanelKind::None ||
            (!m_overlayPanelOrder.empty() && m_overlayPanelOrder.back() == panel))
            return;
        const auto it = std::find(m_overlayPanelOrder.begin(), m_overlayPanelOrder.end(), panel);
        if (it == m_overlayPanelOrder.end())
            return;
        m_overlayPanelOrder.erase(it);
        m_overlayPanelOrder.push_back(panel);
        Invalidate();
    }

    bool HandleOverlayPanelPointerDown(OverlayPanelKind panel, int x, int y)
    {
        switch (panel) {
        case OverlayPanelKind::MapControls: return HandleMapControlsPointerDown(x, y);
        case OverlayPanelKind::NoteEditor: return HandleNotePointerDown(x, y);
        case OverlayPanelKind::Countdown: return HandleCountdownPointerDown(x, y);
        case OverlayPanelKind::RoadIncidents: return HandleRoadIncidentPanelPointerDown(x, y);
        case OverlayPanelKind::AllIncidents: return HandleAllIncidentsPointerDown(x, y);
        case OverlayPanelKind::RoadDepictions: return HandleRoadDepictionsPointerDown(x, y);
        case OverlayPanelKind::Notification: return HandleNotificationPointerDown(x, y);
        case OverlayPanelKind::Users: return HandleUsersPanelPointerDown(x, y);
        case OverlayPanelKind::PrivateChat: return HandlePrivateChatPointerDown(x, y);
        case OverlayPanelKind::ResponderChat: return HandleResponderChatPointerDown(x, y);
        case OverlayPanelKind::Comms: return HandleCommsIndicatorPointerDown(x, y);
        case OverlayPanelKind::Fps: return HandleFpsCounterPointerDown(x, y);
        case OverlayPanelKind::None: break;
        }
        return false;
    }

    bool HitAllIncidentsInterface(int x, int y) const
    {
        if (!m_allIncidents.Visible())
            return false;
        RECT client{};
        GetClientRect(m_hwnd, &client);
        return m_allIncidents.HitTest(client.right, client.bottom, x, y);
    }

    bool HandleAllIncidentsRequest(AllIncidentsOverlay::Request request)
    {
        using Action = AllIncidentsOverlay::Action;
        if (request.readStateChanged && m_onAllIncidentsReadChanged)
            m_onAllIncidentsReadChanged();
        switch (request.action) {
        case Action::None: return false;
        case Action::Close:
            m_allIncidents.Hide();
            ClearOverlayInputFocus();
            NotifyOverlayPositionsChanged();
            break;
        case Action::LayoutChanged:
            NotifyOverlayPositionsChanged();
            break;
        case Action::Refresh:
            if (m_onAllIncidentsRefresh)
                m_onAllIncidentsRefresh(request.tab);
            break;
        case Action::Select:
            if (m_onAllIncidentsSelect)
                m_onAllIncidentsSelect(request.tab, request.id);
            break;
        case Action::Redraw: break;
        }
        Invalidate();
        return true;
    }

    bool HandleAllIncidentsPointerDown(int x, int y)
    {
        const auto view = BuildViewState();
        SetOverlayInputFocus(OverlayInputFocus::AllIncidents);
        m_dragging = false;
        m_allIncidentsPointerDown = true;
        SetCapture(m_hwnd);
        HandleAllIncidentsRequest(m_allIncidents.PointerDown(view.width, view.height, x, y, m_overlayUi));
        return true;
    }

    void HandleAllIncidentsRightClick(int x, int y)
    {
        const auto view = BuildViewState();
        auto target = m_allIncidents.HitTestRow(view.width, view.height, x, y);
        if (target.id.empty()) {
            HideOverlayContextMenus();
            return;
        }

        const wchar_t* sourceType = nullptr;
        switch (target.tab) {
        case AllIncidentsTab::Roads: sourceType = L"incident"; break;
        case AllIncidentsTab::Earthquakes: sourceType = L"earthquake"; break;
        case AllIncidentsTab::WeatherSystems: sourceType = L"weather_system"; break;
        case AllIncidentsTab::WeatherWarnings: sourceType = L"weather_warning"; break;
        case AllIncidentsTab::Floods: sourceType = L"flood"; break;
        case AllIncidentsTab::Count: return;
        }
        SetFocus(m_hwnd);
        SetOverlayInputFocus(OverlayInputFocus::AllIncidents);
        ShowMapContextMenu(x, y, {
            .sourceType = sourceType,
            .id = std::move(target.id),
            .excluded = target.excluded,
            .unreadTab = target.tab,
            .unreadKey = std::move(target.unreadKey)
        });
    }

    void FinishAllIncidentsPointer()
    {
        m_allIncidentsPointerDown = false;
        m_leftButtonDown = false;
        if (m_allIncidents.EndPointer())
            NotifyOverlayPositionsChanged();
        Invalidate();
    }

    void DrawAllIncidents(const ViewState& view)
    {
        if (!m_allIncidents.Visible() || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;
        const bool hot = m_allIncidents.HitTest(view.width, view.height, m_hoverPoint.x, m_hoverPoint.y) &&
            TopOverlayPanelAt(m_hoverPoint.x, m_hoverPoint.y) == OverlayPanelKind::AllIncidents;
        m_allIncidents.Draw(view.width, view.height, hot ? m_hoverPoint : POINT{ -1, -1 },
            m_leftButtonDown, m_rt.Get(), m_overlayUi,
            { m_severeBrush.Get(), m_moderateBrush.Get(), m_minorBrush.Get(), m_unknownBrush.Get() });
    }

    bool HitRoadDepictionsInterface(int x, int y) const
    {
        if (!m_roadDepictions.Visible())
            return false;
        RECT client{};
        GetClientRect(m_hwnd, &client);
        return m_roadDepictions.HitTest(client.right, client.bottom, x, y);
    }

    void HandleRoadDepictionsRequest(const RoadDepictionsOverlay::Request& request)
    {
        using Action = RoadDepictionsOverlay::Action;
        switch (request.action) {
        case Action::None: return;
        case Action::Close:
            if (m_roadDepictions.EndPointer())
                NotifyOverlayPositionsChanged();
            m_roadDepictions.Hide();
            ClearOverlayInputFocus();
            break;
        case Action::ToggleRoad:
        case Action::AddRoads:
        case Action::RemoveRoad:
        case Action::ShowAll:
        case Action::HideAll:
            if (m_onRoadDepictions)
                m_onRoadDepictions(request.action, request.text);
            break;
        case Action::Redraw: break;
        }
        Invalidate();
    }

    bool HandleRoadDepictionsPointerDown(int x, int y)
    {
        HideOverlayContextMenus();
        SetOverlayInputFocus(OverlayInputFocus::RoadDepictions);
        m_dragging = false;
        m_roadDepictionsPointerDown = true;
        SetCapture(m_hwnd);
        RECT client{};
        GetClientRect(m_hwnd, &client);
        HandleRoadDepictionsRequest(m_roadDepictions.PointerDown(client.right, client.bottom, x, y));
        return true;
    }

    void FinishRoadDepictionsPointer()
    {
        m_roadDepictionsPointerDown = false;
        m_leftButtonDown = false;
        if (m_roadDepictions.EndPointer())
            NotifyOverlayPositionsChanged();
        Invalidate();
    }

    void HandleRoadDepictionsKeyDown(WPARAM key, bool repeat)
    {
        RECT client{};
        GetClientRect(m_hwnd, &client);
        const bool editing = m_roadDepictions.InputFocused(client.right, client.bottom);
        const bool control = (GetKeyState(VK_CONTROL) & 0x8000) != 0;
        const bool shift = (GetKeyState(VK_SHIFT) & 0x8000) != 0;
        if (repeat && (key == VK_RETURN || (!editing && (key == VK_DELETE || key == VK_SPACE))))
            return;
        if (editing && control && key == 'V') {
            if (OpenClipboard(m_hwnd)) {
                if (HGLOBAL data = GetClipboardData(CF_UNICODETEXT)) {
                    if (const auto* text = static_cast<const wchar_t*>(GlobalLock(data))) {
                        const size_t limit = std::min(GlobalSize(data) / sizeof(wchar_t),
                            RoadDepictionsOverlay::MaxInputLength);
                        if (m_roadDepictions.InsertText(std::wstring_view(text, wcsnlen_s(text, limit))))
                            Invalidate();
                        GlobalUnlock(data);
                    }
                }
                CloseClipboard();
            }
            return;
        }
        HandleRoadDepictionsRequest(m_roadDepictions.KeyDown(client.right, client.bottom, key, shift, control));
    }

    void DrawRoadDepictionsOverlay(const ViewState& view)
    {
        if (!m_roadDepictions.Visible() || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;
        const bool hot = m_roadDepictions.HitTest(view.width, view.height, m_hoverPoint.x, m_hoverPoint.y) &&
            TopOverlayPanelAt(m_hoverPoint.x, m_hoverPoint.y) == OverlayPanelKind::RoadDepictions;
        const bool focused = m_overlayInputFocus == OverlayInputFocus::RoadDepictions && GetFocus() == m_hwnd;
        m_roadDepictions.Draw(view.width, view.height, hot ? m_hoverPoint : POINT{ -1, -1 },
            m_leftButtonDown, focused, m_showRoadDepictions, m_displayWorldMap, m_rt.Get(), m_overlayUi);
    }

    D2D1_RECT_F AllIncidentsMapFocusRect(const ViewState& view) const
    {
        const auto viewport = D2D1::RectF(0.0f, 0.0f, static_cast<float>(view.width), static_cast<float>(view.height));
        const auto panel = m_allIncidents.Bounds(view.width, view.height);
        if (panel.right <= panel.left)
            return viewport;

        // Find a clear rectangle to frame the incident in, including when this
        // panel is dragged or other large overlays are open beside it.
        std::vector<D2D1_RECT_F> obstacles;
        std::vector<float> edges{ viewport.left, viewport.right };
        const auto add = [&](const D2D1_RECT_F& bounds) {
            if (bounds.right <= bounds.left || bounds.bottom <= bounds.top)
                return;
            constexpr float gap = 12.0f;
            const auto rect = D2D1::RectF(
                std::max(viewport.left, bounds.left - gap), std::max(viewport.top, bounds.top - gap),
                std::min(viewport.right, bounds.right + gap), std::min(viewport.bottom, bounds.bottom + gap));
            if (rect.right <= rect.left || rect.bottom <= rect.top)
                return;
            obstacles.push_back(rect);
            edges.push_back(rect.left);
            edges.push_back(rect.right);
        };
        add(panel);
        const auto road = BuildRoadIncidentPanelLayout(view);
        if (road.hasPanel)
            add(road.progress <= 0.04f ? road.collapsedRect : road.panelRect);
        const auto history = BuildNotificationLayout(view);
        if (m_showNotificationHistory && history.hasHistory)
            add(history.historyProgress <= 0.04f ? history.historyCollapsedRect : history.historyRect);
        const auto users = BuildUsersPanelLayout(view);
        if (users.hasPanel)
            add(users.progress <= 0.04f ? users.collapsedRect : users.panelRect);
        const auto privateChat = BuildPrivateChatLayout(view);
        if (privateChat.hasPanel)
            add(privateChat.panelRect);
        const auto responders = BuildResponderChatLayout(view);
        add(responders.progress <= 0.04f ? responders.collapsedRect : responders.panelRect);
        if (m_showToolbarPanel)
            add(BuildToolbarPanelRect());
        if (m_hasActiveNotification && m_hasLastActiveNotificationRect)
            add(m_lastActiveNotificationRect);

        auto best = viewport;
        float bestScore = 0.0f;
        const auto consider = [&](float left, float top, float right, float bottom) {
            const float width = right - left;
            const float height = bottom - top;
            if (width <= 0.0f || height <= 0.0f)
                return;
            const float score = width * height * std::min(1.0f, std::min(width, height) / 96.0f);
            if (score > bestScore) {
                best = D2D1::RectF(left, top, right, bottom);
                bestScore = score;
            }
        };
        std::sort(edges.begin(), edges.end());
        edges.erase(std::unique(edges.begin(), edges.end()), edges.end());
        std::sort(obstacles.begin(), obstacles.end(), [](const auto& a, const auto& b) { return a.top < b.top; });
        for (size_t i = 0; i + 1 < edges.size(); ++i) {
            for (size_t j = i + 1; j < edges.size(); ++j) {
                const float left = edges[i];
                const float right = edges[j];
                float y = viewport.top;
                for (const auto& obstacle : obstacles) {
                    if (obstacle.left >= right || obstacle.right <= left)
                        continue;
                    consider(left, y, right, obstacle.top);
                    y = std::max(y, obstacle.bottom);
                }
                consider(left, y, right, viewport.bottom);
            }
        }
        if (bestScore == 0.0f) {
            consider(0.0f, 0.0f, panel.left, viewport.bottom);
            consider(panel.right, 0.0f, viewport.right, viewport.bottom);
            consider(0.0f, 0.0f, viewport.right, panel.top);
            consider(0.0f, panel.bottom, viewport.right, viewport.bottom);
        }
        return best;
    }

    void PlaceMapCenterBesideAllIncidents()
    {
        const auto view = BuildViewState();
        const auto focus = AllIncidentsMapFocusRect(view);
        const double dx = (view.width - focus.left - focus.right) * 0.5;
        const double dy = (view.height - focus.top - focus.bottom) * 0.5;
        if (dx == 0.0 && dy == 0.0)
            return;
        const GeoPoint center = WorldToGeo(view.centerWorld.x + dx, view.centerWorld.y + dy, m_zoom);
        m_centerLat = center.lat;
        m_centerLon = center.lon;
    }

    bool HitOverlayContextMenu(int x, int y) const
    {
        return (m_notificationContextMenuVisible && PointInRect(x, y, m_notificationContextMenuRect)) ||
            (m_chatContextMenuVisible && PointInRect(x, y, m_chatContextMenuRect)) ||
            (m_userContextMenuVisible && PointInRect(x, y, m_userContextMenuRect)) ||
            (m_countdownPresetContextMenuVisible && PointInRect(x, y, m_countdownPresetContextMenuRect)) ||
            (m_mapDisplayContextMenuVisible && PointInRect(x, y, m_mapDisplayContextMenuRect)) ||
            (m_mapContextMenu && PointInRect(x, y, m_mapContextMenu->bounds));
    }

    bool HideOverlayContextMenus()
    {
        if (!m_notificationContextMenuVisible && !m_chatContextMenuVisible &&
            !m_userContextMenuVisible && !m_countdownPresetContextMenuVisible &&
            !m_mapDisplayContextMenuVisible && !m_mapContextMenu)
            return false;

        m_notificationContextMenuVisible = false;
        m_notificationContextMenuIndex = static_cast<size_t>(-1);
        m_chatContextMenuVisible = false;
        m_chatContextMenuIndex = static_cast<size_t>(-1);
        m_userContextMenuVisible = false;
        m_userContextMenuIndex = static_cast<size_t>(-1);
        m_countdownPresetContextMenuVisible = false;
        m_countdownPresetContextMenuIndex = static_cast<size_t>(-1);
        m_mapDisplayContextMenuVisible = false;
        m_mapContextMenu.reset();
        Invalidate();
        return true;
    }

    bool HandleMapControlsRightClick(int x, int y)
    {
        if (!m_showToolbarPanel || !PointInRect(x, y, BuildMapDisplayUkButtonRect()))
        {
            return false;
        }

        HideOverlayContextMenus();
        m_mapDisplayContextMenuVisible = true;
        m_mapDisplayContextMenuRect = BuildOverlayContextMenuRect(x, y, 164.0f, 48.0f);
        ClearOverlayInputFocus();
        Invalidate();
        return true;
    }

    void HandleMapRightClick(int x, int y)
    {
        if (HitAnyOverlayInterface(x, y))
            return;

        MapContextMenu menu;
        auto& id = menu.id;
        id = HitTestAlert(x, y);
        if (!id.empty()) {
            menu.sourceType = L"incident";
            for (const TrafficAlert& alert : m_alerts) {
                if (alert.id == id) {
                    menu.excluded = alert.excluded;
                    break;
                }
            }
        }
        else if (!(id = HitTestEarthquake(x, y)).empty()) {
            menu.sourceType = L"earthquake";
            for (const EarthquakeEvent& event : m_earthquakes) {
                if (event.id == id) {
                    menu.excluded = event.excluded;
                    break;
                }
            }
        }
        else if (!(id = HitTestWeatherSystem(x, y)).empty()) {
            menu.sourceType = L"weather_system";
            for (const WeatherSystemEvent& system : m_weatherSystems) {
                if (system.id == id) {
                    menu.excluded = system.excluded;
                    break;
                }
            }
        }
        else if (!(id = HitTestWeatherWarning(x, y).id).empty()) {
            menu.sourceType = L"weather_warning";
            for (const WeatherWarningEvent& warning : m_weatherWarnings) {
                if (warning.id == id) {
                    menu.excluded = warning.excluded;
                    break;
                }
            }
        }
        else if (!(id = HitTestFlood(x, y)).empty()) {
            menu.sourceType = L"flood";
            for (const FloodEvent& flood : m_floods) {
                if (flood.id == id) {
                    menu.excluded = flood.excluded;
                    break;
                }
            }
        }

        // Keep polygon editing's right-click gestures while capture is active.
        if (m_polygonCaptureActive && id.empty()) {
            HandlePolygonRightClick(x, y);
            return;
        }
        if (!m_polygonCaptureActive)
            menu.noteAnchor = ScreenToGeo(x, y);

        SetFocus(m_hwnd);
        ClearOverlayInputFocus();
        ShowMapContextMenu(x, y, std::move(menu));
    }

    bool ShowMapContextMenu(int x, int y, MapContextMenu menu)
    {
        if (!menu.unreadKey.empty())
            menu.items.push_back({ MapContextAction::MarkAsRead, L"Mark as Read" });
        if (!menu.id.empty()) {
            menu.items.push_back({ MapContextAction::ToggleExclusion,
                menu.excluded ? L"Remove from exclusion" : L"Add to exclusion" });
        }
        if (menu.noteAnchor)
            menu.items.push_back({ MapContextAction::AddNote, L"Add Note" });
        if (menu.items.empty())
            return false;

        HideOverlayContextMenus();
        menu.bounds = BuildOverlayContextMenuRect(x, y, 188.0f, 48.0f + (menu.items.size() - 1) * 41.0f);
        m_mapContextMenu = std::move(menu);
        Invalidate();
        return true;
    }

    struct RoadIncidentPanelLayout
    {
        D2D1_RECT_F panelRect{};
        D2D1_RECT_F collapsedRect{};
        D2D1_RECT_F collapsedDragRect{};
        D2D1_RECT_F toggleRect{};
        D2D1_RECT_F closeRect{};
        D2D1_RECT_F dragRect{};
        D2D1_RECT_F searchRect{};
        D2D1_RECT_F severityRect{};
        D2D1_RECT_F listRect{};
        D2D1_RECT_F detailsRect{};
        D2D1_RECT_F scrollTrack{};
        D2D1_RECT_F detailsScrollTrack{};
        float progress = 1.0f;
        bool hasPanel = false;
    };

    static bool IsScotlandIncident(const TrafficAlert& alert)
    {
        return alert.id.rfind(L"traffic-scotland:", 0) == 0 ||
            ToLower(alert.region).find(L"scotland") != std::wstring::npos;
    }

    RoadIncidentPanelLayout BuildRoadIncidentPanelLayout(const ViewState& view) const
    {
        RoadIncidentPanelLayout layout;
        if (!m_showRoadIncidentPanel)
            return layout;

        const float width = MinValue(430.0f, MaxValue(300.0f, static_cast<float>(view.width) - 2.0f * kOverlayUiMargin));
        const float height = MinValue(760.0f, MaxValue(430.0f, static_cast<float>(view.height) - 2.0f * kOverlayUiMargin));
        constexpr float collapsedWidth = 172.0f;
        const float baseLeft = kOverlayUiMargin;
        const float baseTop = kOverlayUiMargin + 120.0f;
        const float clampWidth = m_roadIncidentPanelCollapsed ? collapsedWidth : width;
        float left = ClampValue(baseLeft + m_roadIncidentPanelOffsetX, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.width) - kOverlayUiMargin - clampWidth));
        float top = ClampValue(baseTop + m_roadIncidentPanelOffsetY, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.height) - kOverlayUiMargin - height));
        D2D1_RECT_F expanded = AvoidActiveNotification(D2D1::RectF(left, top, left + width, top + height));
        left = expanded.left;
        top = expanded.top;
        layout.progress = ClampValue(m_roadIncidentPanelOpenProgress, 0.0f, 1.0f);
        left -= (1.0f - layout.progress) * MaxValue(0.0f, width - collapsedWidth);
        layout.panelRect = D2D1::RectF(left, top, left + width, top + height);
        layout.toggleRect = D2D1::RectF(layout.panelRect.right - 34.0f, layout.panelRect.top + 10.0f,
            layout.panelRect.right - 10.0f, layout.panelRect.top + 36.0f);
        layout.collapsedRect = D2D1::RectF(
            layout.panelRect.right - collapsedWidth,
            layout.panelRect.top,
            layout.panelRect.right,
            layout.panelRect.top + 46.0f);
        layout.collapsedDragRect = D2D1::RectF(
            layout.collapsedRect.left + 10.0f,
            layout.collapsedRect.top,
            layout.toggleRect.left - 6.0f,
            layout.collapsedRect.bottom);
        layout.closeRect = D2D1::RectF(layout.panelRect.right - 66.0f, layout.panelRect.top + 10.0f,
            layout.panelRect.right - 42.0f, layout.panelRect.top + 36.0f);
        layout.dragRect = D2D1::RectF(layout.panelRect.left + 12.0f, layout.panelRect.top,
            layout.closeRect.left - 8.0f, layout.panelRect.top + 48.0f);
        layout.searchRect = D2D1::RectF(layout.panelRect.left + 12.0f, layout.panelRect.top + 56.0f,
            layout.panelRect.right - 144.0f, layout.panelRect.top + 90.0f);
        layout.severityRect = D2D1::RectF(layout.searchRect.right + 8.0f, layout.searchRect.top,
            layout.panelRect.right - 12.0f, layout.searchRect.bottom);
        layout.detailsRect = D2D1::RectF(layout.panelRect.left + 12.0f, layout.panelRect.bottom - 194.0f,
            layout.panelRect.right - 22.0f, layout.panelRect.bottom - 12.0f);
        layout.listRect = D2D1::RectF(layout.panelRect.left + 12.0f, layout.searchRect.bottom + 10.0f,
            layout.panelRect.right - 22.0f, layout.detailsRect.top - 10.0f);
        layout.scrollTrack = D2D1::RectF(layout.listRect.right + 4.0f, layout.listRect.top,
            layout.panelRect.right - 10.0f, layout.listRect.bottom);
        layout.detailsScrollTrack = D2D1::RectF(layout.detailsRect.right + 4.0f, layout.detailsRect.top + 8.0f,
            layout.panelRect.right - 10.0f, layout.detailsRect.bottom);
        layout.hasPanel = true;
        return layout;
    }

    float RoadIncidentPanelContentHeight() const
    {
        bool hasEngland = false;
        bool hasScotland = false;
        for (const TrafficAlert& alert : m_roadIncidentPanelAlerts) {
            if (IsScotlandIncident(alert)) hasScotland = true; else hasEngland = true;
        }
        return static_cast<float>(m_roadIncidentPanelAlerts.size()) * 47.0f +
            (hasEngland ? 25.0f : 0.0f) + (hasScotland ? 25.0f : 0.0f);
    }

    float MaxRoadIncidentPanelScroll(const RoadIncidentPanelLayout& layout) const
    {
        if (!layout.hasPanel)
            return 0.0f;
        return MaxValue(0.0f, RoadIncidentPanelContentHeight() - (layout.listRect.bottom - layout.listRect.top));
    }

    const TrafficAlert* SelectedRoadIncidentPanelAlert() const
    {
        for (const TrafficAlert& alert : m_roadIncidentPanelAlerts) {
            if (alert.id == m_selectedId)
                return &alert;
        }
        return nullptr;
    }

    float RoadIncidentDetailsContentHeight(const RoadIncidentPanelLayout& layout) const
    {
        const TrafficAlert* alert = SelectedRoadIncidentPanelAlert();
        if (!alert)
            return 0.0f;
        return m_overlayUi.MeasureTextHeight(BuildAlertDetails(*alert), m_overlayUi.BodyFormat(),
            MaxValue(40.0f, layout.detailsRect.right - layout.detailsRect.left - 8.0f)) + 18.0f;
    }

    float MaxRoadIncidentDetailsScroll(const RoadIncidentPanelLayout& layout) const
    {
        return MaxValue(0.0f, RoadIncidentDetailsContentHeight(layout) -
            (layout.detailsRect.bottom - layout.detailsRect.top));
    }

    bool SetRoadIncidentScrollFromThumbY(float y, float dragOffset, bool details)
    {
        const RoadIncidentPanelLayout layout = BuildRoadIncidentPanelLayout(BuildViewState());
        if (!layout.hasPanel || layout.progress <= 0.04f)
            return false;
        const D2D1_RECT_F track = details ? layout.detailsScrollTrack : layout.scrollTrack;
        const float viewport = details
            ? layout.detailsRect.bottom - layout.detailsRect.top
            : layout.listRect.bottom - layout.listRect.top;
        const float content = details
            ? RoadIncidentDetailsContentHeight(layout)
            : RoadIncidentPanelContentHeight();
        float& scroll = details ? m_roadIncidentDetailsScroll : m_roadIncidentPanelScroll;
        if (content <= viewport)
            return false;
        const D2D1_RECT_F thumb = ScrollbarThumbRect(track, content, viewport, scroll);
        const float thumbHeight = thumb.bottom - thumb.top;
        const float travel = MaxValue(1.0f, (track.bottom - track.top) - thumbHeight);
        const float thumbTop = ClampValue(y - dragOffset, track.top, track.bottom - thumbHeight);
        scroll = ClampValue(((thumbTop - track.top) / travel) * MaxValue(0.0f, content - viewport),
            0.0f, MaxValue(0.0f, content - viewport));
        Invalidate();
        return true;
    }

    size_t RoadIncidentPanelIndexAtPoint(int x, int y) const
    {
        const RoadIncidentPanelLayout layout = BuildRoadIncidentPanelLayout(BuildViewState());
        if (!layout.hasPanel || !PointInRect(x, y, layout.listRect))
            return static_cast<size_t>(-1);
        const float contentY = static_cast<float>(y) - layout.listRect.top + m_roadIncidentPanelScroll;
        float cursor = 0.0f;
        for (int group = 0; group < 2; ++group) {
            bool hasGroup = false;
            for (const TrafficAlert& alert : m_roadIncidentPanelAlerts) {
                if (IsScotlandIncident(alert) == (group == 1)) { hasGroup = true; break; }
            }
            if (!hasGroup) continue;
            cursor += 25.0f;
            for (size_t i = 0; i < m_roadIncidentPanelAlerts.size(); ++i) {
                if (IsScotlandIncident(m_roadIncidentPanelAlerts[i]) != (group == 1)) continue;
                if (contentY >= cursor && contentY < cursor + 47.0f)
                    return i;
                cursor += 47.0f;
            }
        }
        return static_cast<size_t>(-1);
    }

    void ClampRoadIncidentPanelOffsets(const ViewState& view)
    {
        const float width = MinValue(430.0f, MaxValue(300.0f, static_cast<float>(view.width) - 2.0f * kOverlayUiMargin));
        const float height = MinValue(760.0f, MaxValue(430.0f, static_cast<float>(view.height) - 2.0f * kOverlayUiMargin));
        constexpr float collapsedWidth = 172.0f;
        const float baseLeft = kOverlayUiMargin;
        const float baseTop = kOverlayUiMargin + 120.0f;
        const float clampWidth = m_roadIncidentPanelCollapsed ? collapsedWidth : width;
        const float left = ClampValue(baseLeft + m_roadIncidentPanelOffsetX, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.width) - kOverlayUiMargin - clampWidth));
        const float top = ClampValue(baseTop + m_roadIncidentPanelOffsetY, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.height) - kOverlayUiMargin - height));
        m_roadIncidentPanelOffsetX = left - baseLeft;
        m_roadIncidentPanelOffsetY = top - baseTop;
    }

    bool HitRoadIncidentPanelInterface(int x, int y) const
    {
        const RoadIncidentPanelLayout layout = BuildRoadIncidentPanelLayout(BuildViewState());
        if (!layout.hasPanel)
            return false;
        if (PointInRect(x, y, layout.toggleRect))
            return true;
        if (layout.progress <= 0.04f)
            return PointInRect(x, y, layout.collapsedRect);
        return layout.progress > 0.04f && PointInRect(x, y, layout.panelRect);
    }

    void NotifyRoadIncidentFilterChanged()
    {
        m_roadIncidentPanelScroll = 0.0f;
        if (m_onRoadIncidentFilter)
            m_onRoadIncidentFilter(m_roadIncidentSearch, m_roadIncidentSeverityIndex);
        Invalidate();
    }

    bool HandleRoadIncidentPanelPointerDown(int x, int y)
    {
        const RoadIncidentPanelLayout layout = BuildRoadIncidentPanelLayout(BuildViewState());
        if (!layout.hasPanel)
            return false;
        if (PointInRect(x, y, layout.toggleRect)) {
            ClearOverlayInputFocus();
            m_roadIncidentPanelCollapsed = !m_roadIncidentPanelCollapsed;
            ClampRoadIncidentPanelOffsets(BuildViewState());
            StartRoadIncidentPanelAnimation(m_roadIncidentPanelCollapsed ? 0.0f : 1.0f);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return true;
        }
        if (layout.progress <= 0.04f && PointInRect(x, y, layout.collapsedDragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingRoadIncidentPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }
        if (layout.progress <= 0.04f || !PointInRect(x, y, layout.panelRect))
            return false;
        if (PointInRect(x, y, layout.closeRect)) {
            if (m_onPanelClose) m_onPanelClose(L"road_incidents");
            return true;
        }
        if (PointInRect(x, y, layout.dragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingRoadIncidentPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }
        if (PointInRect(x, y, layout.searchRect)) {
            SetOverlayInputFocus(OverlayInputFocus::RoadSearch);
            Invalidate();
            return true;
        }
        if (PointInRect(x, y, layout.severityRect)) {
            ClearOverlayInputFocus();
            m_roadIncidentSeverityIndex = (m_roadIncidentSeverityIndex + 1) % 5;
            NotifyRoadIncidentFilterChanged();
            return true;
        }
        const float listContent = RoadIncidentPanelContentHeight();
        const float listViewport = layout.listRect.bottom - layout.listRect.top;
        if (listContent > listViewport && PointInRect(x, y, layout.scrollTrack)) {
            const D2D1_RECT_F thumb = ScrollbarThumbRect(
                layout.scrollTrack, listContent, listViewport, m_roadIncidentPanelScroll);
            m_draggingRoadIncidentPanelScrollbar = true;
            m_roadIncidentScrollbarDragOffset = PointInRect(x, y, thumb)
                ? static_cast<float>(y) - thumb.top
                : (thumb.bottom - thumb.top) * 0.5f;
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            SetRoadIncidentScrollFromThumbY(static_cast<float>(y), m_roadIncidentScrollbarDragOffset, false);
            return true;
        }
        const float detailsContent = RoadIncidentDetailsContentHeight(layout);
        const float detailsViewport = layout.detailsRect.bottom - layout.detailsRect.top;
        if (detailsContent > detailsViewport && PointInRect(x, y, layout.detailsScrollTrack)) {
            const D2D1_RECT_F thumb = ScrollbarThumbRect(
                layout.detailsScrollTrack, detailsContent, detailsViewport, m_roadIncidentDetailsScroll);
            m_draggingRoadIncidentDetailsScrollbar = true;
            m_roadIncidentDetailsScrollbarDragOffset = PointInRect(x, y, thumb)
                ? static_cast<float>(y) - thumb.top
                : (thumb.bottom - thumb.top) * 0.5f;
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            SetRoadIncidentScrollFromThumbY(static_cast<float>(y), m_roadIncidentDetailsScrollbarDragOffset, true);
            return true;
        }
        const size_t index = RoadIncidentPanelIndexAtPoint(x, y);
        if (index < m_roadIncidentPanelAlerts.size()) {
            ClearOverlayInputFocus();
            m_roadIncidentDetailsScroll = 0.0f;
            if (m_onSelect) m_onSelect(m_roadIncidentPanelAlerts[index].id);
            return true;
        }
        ClearOverlayInputFocus();
        return true;
    }

    bool HandleRoadIncidentPanelRightClick(int x, int y)
    {
        const size_t index = RoadIncidentPanelIndexAtPoint(x, y);
        if (index >= m_roadIncidentPanelAlerts.size())
            return false;
        const TrafficAlert& alert = m_roadIncidentPanelAlerts[index];
        ClearOverlayInputFocus();
        return ShowMapContextMenu(x, y, {
            .sourceType = L"incident",
            .id = alert.id,
            .excluded = alert.excluded
        });
    }

    bool HandleRoadIncidentSearchKeyDown(WPARAM key)
    {
        if (key == VK_ESCAPE) { ClearOverlayInputFocus(); return true; }
        if (key == VK_BACK) {
            if (!m_roadIncidentSearch.empty()) {
                m_roadIncidentSearch.pop_back();
                NotifyRoadIncidentFilterChanged();
            }
            return true;
        }
        return false;
    }

    bool HandleRoadIncidentSearchChar(WPARAM ch)
    {
        if (ch < 0x20 || ch == 0x7f)
            return true;
        if (m_roadIncidentSearch.size() < 160) {
            m_roadIncidentSearch.push_back(static_cast<wchar_t>(ch));
            NotifyRoadIncidentFilterChanged();
        }
        return true;
    }

    void DrawRoadIncidentPanel(const ViewState& view)
    {
        const RoadIncidentPanelLayout layout = BuildRoadIncidentPanelLayout(view);
        if (!layout.hasPanel || !m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;
        const OverlayButton toggle = MakeOverlayButton(m_roadIncidentPanelCollapsed ? L">" : L"<", layout.toggleRect);
        if (layout.progress <= 0.04f) {
            m_overlayUi.DrawGlassPanel(layout.collapsedRect, 10.0f);
            m_overlayUi.DrawLabel(L"Road Incidents", m_overlayUi.TitleFormat(),
                D2D1::RectF(
                    layout.collapsedRect.left + 12.0f,
                    layout.collapsedRect.top + 11.0f,
                    layout.toggleRect.left - 6.0f,
                    layout.collapsedRect.bottom - 7.0f));
            m_overlayUi.DrawButton(toggle);
            return;
        }
        m_roadIncidentDetailsScroll = ClampValue(
            m_roadIncidentDetailsScroll, 0.0f, MaxRoadIncidentDetailsScroll(layout));
        m_overlayUi.DrawGlassPanel(layout.panelRect, 12.0f);
        m_overlayUi.DrawLabel(L"Road Incidents", m_overlayUi.TitleFormat(),
            D2D1::RectF(layout.panelRect.left + 14.0f, layout.panelRect.top + 10.0f, layout.closeRect.left - 8.0f, layout.panelRect.top + 38.0f));
        m_overlayUi.DrawButton(MakeOverlayButton(L"X", layout.closeRect));
        m_overlayUi.DrawButton(toggle);
        OverlayTextBox search;
        search.text = m_roadIncidentSearch;
        search.placeholder = L"Search incidents";
        search.bounds = layout.searchRect;
        search.focused = m_overlayInputFocus == OverlayInputFocus::RoadSearch;
        m_overlayUi.DrawTextBox(search);
        static const wchar_t* severityLabels[] = { L"All", L"Severe", L"Moderate", L"Minor", L"Unknown" };
        m_overlayUi.DrawButton(MakeOverlayButton(severityLabels[m_roadIncidentSeverityIndex], layout.severityRect));

        m_rt->PushAxisAlignedClip(layout.listRect, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        float y = layout.listRect.top - m_roadIncidentPanelScroll;
        for (int group = 0; group < 2; ++group) {
            bool hasGroup = false;
            for (const TrafficAlert& alert : m_roadIncidentPanelAlerts) {
                if (IsScotlandIncident(alert) == (group == 1)) { hasGroup = true; break; }
            }
            if (!hasGroup) continue;
            m_overlayUi.DrawLabel(group == 0 ? L"England" : L"Scotland", m_overlayUi.ControlFormat(),
                D2D1::RectF(layout.listRect.left + 4.0f, y + 3.0f, layout.listRect.right - 4.0f, y + 23.0f), m_overlayUi.MutedTextBrush());
            y += 25.0f;
            for (size_t i = 0; i < m_roadIncidentPanelAlerts.size(); ++i) {
                const TrafficAlert& alert = m_roadIncidentPanelAlerts[i];
                if (IsScotlandIncident(alert) != (group == 1)) continue;
                const D2D1_RECT_F row = D2D1::RectF(layout.listRect.left, y, layout.listRect.right, y + 43.0f);
                if (row.bottom >= layout.listRect.top && row.top <= layout.listRect.bottom) {
                    OverlayButton background = MakeOverlayButton(L"", row);
                    background.hot = background.hot || alert.id == m_selectedId;
                    m_overlayUi.DrawButton(background);
                    m_overlayUi.DrawLabel(BuildSeverityDisplay(alert.severity), m_overlayUi.SmallFormat(),
                        D2D1::RectF(row.left + 7.0f, row.top + 5.0f, row.left + 78.0f, row.top + 22.0f), BrushForSeverity(alert.severity));
                    ID2D1Brush* summaryBrush = alert.excluded ? m_exclusionBrush.Get() : m_overlayUi.TextBrush();
                    m_overlayUi.DrawLabel(BuildAlertSummary(alert), m_overlayUi.BodyFormat(),
                        D2D1::RectF(row.left + 82.0f, row.top + 3.0f, row.right - 7.0f, row.top + 23.0f), summaryBrush);
                    m_overlayUi.DrawLabel(alert.updatedText, m_overlayUi.SmallFormat(),
                        D2D1::RectF(row.left + 82.0f, row.top + 24.0f, row.right - 7.0f, row.bottom - 2.0f), m_overlayUi.MutedTextBrush());
                }
                y += 47.0f;
            }
        }
        m_rt->PopAxisAlignedClip();
        m_overlayUi.DrawScrollbar(layout.scrollTrack, RoadIncidentPanelContentHeight(),
            layout.listRect.bottom - layout.listRect.top, m_roadIncidentPanelScroll);
        m_overlayUi.DrawSeparator(layout.detailsRect.left, layout.detailsRect.right, layout.detailsRect.top);
        const TrafficAlert* selectedAlert = SelectedRoadIncidentPanelAlert();
        if (selectedAlert) {
            const float detailsHeight = RoadIncidentDetailsContentHeight(layout);
            m_rt->PushAxisAlignedClip(layout.detailsRect, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
            m_overlayUi.DrawLabel(BuildAlertDetails(*selectedAlert), m_overlayUi.BodyFormat(),
                D2D1::RectF(layout.detailsRect.left + 4.0f, layout.detailsRect.top + 8.0f - m_roadIncidentDetailsScroll,
                    layout.detailsRect.right - 4.0f, layout.detailsRect.top + detailsHeight - m_roadIncidentDetailsScroll));
            m_rt->PopAxisAlignedClip();
            m_overlayUi.DrawScrollbar(layout.detailsScrollTrack, detailsHeight,
                layout.detailsRect.bottom - layout.detailsRect.top, m_roadIncidentDetailsScroll);
        }
        else {
            m_overlayUi.DrawLabel(m_roadIncidentPanelAlerts.empty() ? L"No incidents match the current filters." : L"Select an incident to view details.",
                m_overlayUi.BodyFormat(), D2D1::RectF(layout.detailsRect.left + 4.0f, layout.detailsRect.top + 10.0f,
                    layout.detailsRect.right - 4.0f, layout.detailsRect.bottom - 4.0f), m_overlayUi.MutedTextBrush());
        }
    }

    struct ResponderChatLayout
    {
        D2D1_RECT_F panelRect{};
        D2D1_RECT_F collapsedRect{};
        D2D1_RECT_F collapsedDragRect{};
        D2D1_RECT_F toggleRect{};
        D2D1_RECT_F contentRect{};
        D2D1_RECT_F inputRect{};
        D2D1_RECT_F sendRect{};
        D2D1_RECT_F clearRect{};
        D2D1_RECT_F dragRect{};
        float progress = 1.0f;
    };

    struct UsersPanelLayout
    {
        D2D1_RECT_F panelRect{};
        D2D1_RECT_F collapsedRect{};
        D2D1_RECT_F collapsedToggleRect{};
        D2D1_RECT_F collapsedDragRect{};
        D2D1_RECT_F toggleRect{};
        D2D1_RECT_F closeRect{};
        D2D1_RECT_F dragRect{};
        D2D1_RECT_F contentRect{};
        float progress = 0.0f;
        bool hasPanel = false;
    };

    struct PrivateChatLayout
    {
        D2D1_RECT_F panelRect{};
        D2D1_RECT_F closeRect{};
        D2D1_RECT_F dragRect{};
        D2D1_RECT_F contentRect{};
        D2D1_RECT_F inputRect{};
        D2D1_RECT_F sendRect{};
        bool hasPanel = false;
    };

    float ResponderChatCollapsedWidth() const
    {
        constexpr float fallbackTitleWidth = 116.0f;
        const float measuredTitleWidth = m_overlayUi.MeasureTextWidth(
            L"Responders Chat", m_overlayUi.TitleFormat(), 4000.0f);
        const float titleWidth = measuredTitleWidth > 1.0f
            ? measuredTitleWidth
            : fallbackTitleWidth;

        // Left padding + toggle + title gap + title + right padding.
        return ClampValue(10.0f + 28.0f + 8.0f + titleWidth + 12.0f, 160.0f, 220.0f);
    }

    ResponderChatLayout BuildResponderChatLayout(const ViewState& view) const
    {
        ResponderChatLayout layout;
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = ClampValue(width * 0.42f, 420.0f, 680.0f);
        const float clippedPanelW = MinValue(panelW, MaxValue(220.0f, width - kOverlayUiMargin * 2.0f));
        const float panelH = ClampValue(height * 0.27f, 168.0f, 238.0f);
        const float tabH = 38.0f;
        const float collapsedW = MinValue(clippedPanelW, ResponderChatCollapsedWidth());
        layout.progress = ClampValue(m_responderChatOpenProgress, 0.0f, 1.0f);
        const float offset = (1.0f - layout.progress) * MaxValue(0.0f, panelH - tabH);
        const float openLeft = ClampValue(
            kOverlayUiMargin + m_responderChatOffsetX,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin -
                (m_responderChatCollapsed ? collapsedW : clippedPanelW)));
        const float openTop = ClampValue(
            height - kOverlayUiMargin - panelH + m_responderChatOffsetY,
            m_responderChatCollapsed
                ? kOverlayUiMargin - (panelH - tabH)
                : kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH));
        const float left = openLeft;
        const float bottom = openTop + panelH + offset;
        layout.panelRect = D2D1::RectF(left, bottom - panelH, left + clippedPanelW, bottom);
        layout.toggleRect = D2D1::RectF(
            layout.panelRect.left + 10.0f,
            layout.panelRect.top + 8.0f,
            layout.panelRect.left + 38.0f,
            layout.panelRect.top + 35.0f);
        layout.collapsedRect = D2D1::RectF(
            layout.panelRect.left,
            layout.panelRect.top,
            layout.panelRect.left + collapsedW,
            layout.panelRect.top + tabH);
        layout.collapsedDragRect = D2D1::RectF(
            layout.toggleRect.right + 6.0f,
            layout.collapsedRect.top,
            layout.collapsedRect.right - 12.0f,
            layout.collapsedRect.bottom);
        layout.sendRect = D2D1::RectF(
            layout.panelRect.right - kOverlayUiPadding - 78.0f,
            layout.panelRect.bottom - kOverlayUiPadding - 32.0f,
            layout.panelRect.right - kOverlayUiPadding,
            layout.panelRect.bottom - kOverlayUiPadding);
        layout.clearRect = D2D1::RectF(
            layout.panelRect.right - kOverlayUiPadding - 72.0f,
            layout.panelRect.top + kOverlayUiPadding - 2.0f,
            layout.panelRect.right - kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding + 25.0f);
        layout.dragRect = D2D1::RectF(
            layout.toggleRect.right + 6.0f,
            layout.panelRect.top,
            layout.clearRect.left - 8.0f,
            layout.panelRect.top + 42.0f);
        layout.inputRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.sendRect.top,
            layout.sendRect.left - 8.0f,
            layout.sendRect.bottom);
        layout.contentRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top + 52.0f,
            layout.panelRect.right - kOverlayUiPadding,
            layout.inputRect.top - 10.0f);

        const D2D1_RECT_F avoided = AvoidActiveNotification(layout.panelRect);
        const float dx = avoided.left - layout.panelRect.left;
        const float dy = avoided.top - layout.panelRect.top;
        layout.panelRect = avoided;
        OffsetOverlayRect(layout.collapsedRect, dx, dy);
        OffsetOverlayRect(layout.collapsedDragRect, dx, dy);
        OffsetOverlayRect(layout.toggleRect, dx, dy);
        OffsetOverlayRect(layout.contentRect, dx, dy);
        OffsetOverlayRect(layout.inputRect, dx, dy);
        OffsetOverlayRect(layout.sendRect, dx, dy);
        OffsetOverlayRect(layout.clearRect, dx, dy);
        OffsetOverlayRect(layout.dragRect, dx, dy);
        return layout;
    }

    UsersPanelLayout BuildUsersPanelLayout(const ViewState& view) const
    {
        UsersPanelLayout layout;
        if (!m_showUsersPanel)
            return layout;

        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = ClampValue(width * 0.20f, 230.0f, 300.0f);
        const float panelH = ClampValue(height * 0.36f, 220.0f, 360.0f);
        const float clippedPanelW = MinValue(panelW, MaxValue(190.0f, width - kOverlayUiMargin * 2.0f));
        const float clippedPanelH = MinValue(panelH, MaxValue(170.0f, height - kOverlayUiMargin * 2.0f - 120.0f));
        const float tabW = 126.0f;

        layout.progress = ClampValue(m_usersPanelOpenProgress, 0.0f, 1.0f);
        const float offset = (1.0f - layout.progress) * MaxValue(0.0f, clippedPanelW - tabW);
        const float openLeft = ClampValue(
            kOverlayUiMargin + m_usersPanelOffsetX,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin -
                (m_usersPanelCollapsed ? tabW : clippedPanelW)));
        const float openTop = ClampValue(
            kOverlayUiMargin + 64.0f + m_usersPanelOffsetY,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - clippedPanelH));
        const float left = openLeft - offset;
        const float top = openTop;
        layout.panelRect = D2D1::RectF(left, top, left + clippedPanelW, top + clippedPanelH);
        layout.closeRect = D2D1::RectF(
            layout.panelRect.right - kOverlayTogglePadding - kOverlayToggleSize,
            layout.panelRect.top + 10.0f,
            layout.panelRect.right - kOverlayTogglePadding,
            layout.panelRect.top + 10.0f + kOverlayToggleSize);
        layout.toggleRect = D2D1::RectF(
            layout.closeRect.left - kOverlayTogglePadding - kOverlayToggleSize,
            layout.panelRect.top + 10.0f,
            layout.closeRect.left - kOverlayTogglePadding,
            layout.panelRect.top + 10.0f + kOverlayToggleSize);
        layout.collapsedRect = D2D1::RectF(
            layout.panelRect.right - tabW,
            layout.panelRect.top,
            layout.panelRect.right,
            layout.panelRect.top + 46.0f);
        layout.collapsedToggleRect = D2D1::RectF(
            layout.collapsedRect.right - 34.0f,
            layout.collapsedRect.top + 10.0f,
            layout.collapsedRect.right - 10.0f,
            layout.collapsedRect.top + 36.0f);
        layout.collapsedDragRect = D2D1::RectF(
            layout.collapsedRect.left + 10.0f,
            layout.collapsedRect.top,
            layout.collapsedToggleRect.left - 6.0f,
            layout.collapsedRect.bottom);
        layout.dragRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top,
            layout.toggleRect.left - kOverlayTogglePadding,
            layout.panelRect.top + 54.0f);
        layout.contentRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top + 58.0f,
            layout.panelRect.right - kOverlayUiPadding,
            layout.panelRect.bottom - kOverlayUiPadding);
        layout.hasPanel = true;

        const D2D1_RECT_F avoided = AvoidActiveNotification(layout.panelRect);
        const float dx = avoided.left - layout.panelRect.left;
        const float dy = avoided.top - layout.panelRect.top;
        layout.panelRect = avoided;
        OffsetOverlayRect(layout.closeRect, dx, dy);
        OffsetOverlayRect(layout.toggleRect, dx, dy);
        OffsetOverlayRect(layout.collapsedRect, dx, dy);
        OffsetOverlayRect(layout.collapsedToggleRect, dx, dy);
        OffsetOverlayRect(layout.collapsedDragRect, dx, dy);
        OffsetOverlayRect(layout.dragRect, dx, dy);
        OffsetOverlayRect(layout.contentRect, dx, dy);
        return layout;
    }

    PrivateChatLayout BuildPrivateChatLayout(const ViewState& view) const
    {
        PrivateChatLayout layout;
        if (!m_privateChatVisible)
            return layout;

        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = MinValue(390.0f, MaxValue(260.0f, width - kOverlayUiMargin * 2.0f));
        const float panelH = MinValue(290.0f, MaxValue(210.0f, height - kOverlayUiMargin * 2.0f));
        const float baseLeft = MaxValue(kOverlayUiMargin, (width - panelW) * 0.50f);
        const float baseTop = MaxValue(kOverlayUiMargin, (height - panelH) * 0.22f);
        const float left = ClampValue(baseLeft + m_privateChatOffsetX, kOverlayUiMargin, MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - panelW));
        const float top = ClampValue(baseTop + m_privateChatOffsetY, kOverlayUiMargin, MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH));

        layout.panelRect = D2D1::RectF(left, top, left + panelW, top + panelH);
        layout.closeRect = D2D1::RectF(layout.panelRect.right - 34.0f, layout.panelRect.top + 10.0f, layout.panelRect.right - 10.0f, layout.panelRect.top + 34.0f);
        layout.dragRect = D2D1::RectF(layout.panelRect.left + kOverlayUiPadding, layout.panelRect.top, layout.closeRect.left - 8.0f, layout.panelRect.top + 42.0f);
        layout.sendRect = D2D1::RectF(layout.panelRect.right - kOverlayUiPadding - 78.0f, layout.panelRect.bottom - kOverlayUiPadding - 32.0f, layout.panelRect.right - kOverlayUiPadding, layout.panelRect.bottom - kOverlayUiPadding);
        layout.inputRect = D2D1::RectF(layout.panelRect.left + kOverlayUiPadding, layout.sendRect.top, layout.sendRect.left - 8.0f, layout.sendRect.bottom);
        layout.contentRect = D2D1::RectF(layout.panelRect.left + kOverlayUiPadding, layout.panelRect.top + 58.0f, layout.panelRect.right - kOverlayUiPadding, layout.inputRect.top - 10.0f);
        layout.hasPanel = true;

        const D2D1_RECT_F avoided = AvoidActiveNotification(layout.panelRect);
        const float dx = avoided.left - layout.panelRect.left;
        const float dy = avoided.top - layout.panelRect.top;
        layout.panelRect = avoided;
        OffsetOverlayRect(layout.closeRect, dx, dy);
        OffsetOverlayRect(layout.dragRect, dx, dy);
        OffsetOverlayRect(layout.contentRect, dx, dy);
        OffsetOverlayRect(layout.inputRect, dx, dy);
        OffsetOverlayRect(layout.sendRect, dx, dy);
        return layout;
    }

    void ClampUsersPanelOffsets(const ViewState& view)
    {
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = ClampValue(width * 0.20f, 230.0f, 300.0f);
        const float panelH = ClampValue(height * 0.36f, 220.0f, 360.0f);
        const float clippedPanelW = MinValue(panelW, MaxValue(190.0f, width - kOverlayUiMargin * 2.0f));
        const float clippedPanelH = MinValue(panelH, MaxValue(170.0f, height - kOverlayUiMargin * 2.0f - 120.0f));
        const float baseTop = kOverlayUiMargin + 64.0f;
        const float clampWidth = m_usersPanelCollapsed ? 126.0f : clippedPanelW;
        const float openLeft = ClampValue(
            kOverlayUiMargin + m_usersPanelOffsetX,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - clampWidth));
        const float openTop = ClampValue(
            baseTop + m_usersPanelOffsetY,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - clippedPanelH));
        m_usersPanelOffsetX = openLeft - kOverlayUiMargin;
        m_usersPanelOffsetY = openTop - baseTop;
    }

    void ClampPrivateChatPanelOffsets(const ViewState& view)
    {
        if (!m_privateChatVisible)
            return;

        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = MinValue(390.0f, MaxValue(260.0f, width - kOverlayUiMargin * 2.0f));
        const float panelH = MinValue(290.0f, MaxValue(210.0f, height - kOverlayUiMargin * 2.0f));
        const float baseLeft = MaxValue(kOverlayUiMargin, (width - panelW) * 0.50f);
        const float baseTop = MaxValue(kOverlayUiMargin, (height - panelH) * 0.22f);
        const float left = ClampValue(baseLeft + m_privateChatOffsetX, kOverlayUiMargin, MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - panelW));
        const float top = ClampValue(baseTop + m_privateChatOffsetY, kOverlayUiMargin, MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH));
        m_privateChatOffsetX = left - baseLeft;
        m_privateChatOffsetY = top - baseTop;
    }

    void ClampResponderChatPanelOffsets(const ViewState& view)
    {
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = ClampValue(width * 0.42f, 420.0f, 680.0f);
        const float clippedPanelW = MinValue(panelW, MaxValue(220.0f, width - kOverlayUiMargin * 2.0f));
        const float panelH = ClampValue(height * 0.27f, 168.0f, 238.0f);
        const float tabH = 38.0f;
        const float collapsedW = MinValue(clippedPanelW, ResponderChatCollapsedWidth());
        const float baseLeft = kOverlayUiMargin;
        const float baseTop = height - kOverlayUiMargin - panelH;
        const float left = ClampValue(
            baseLeft + m_responderChatOffsetX,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin -
                (m_responderChatCollapsed ? collapsedW : clippedPanelW)));
        const float top = ClampValue(
            baseTop + m_responderChatOffsetY,
            m_responderChatCollapsed
                ? kOverlayUiMargin - (panelH - tabH)
                : kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH));
        m_responderChatOffsetX = left - baseLeft;
        m_responderChatOffsetY = top - baseTop;
    }

    void ClampNotificationHistoryPanelOffsets(const ViewState& view)
    {
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float usableW = MaxValue(1.0f, width - kOverlayUiMargin * 2.0f);
        const float usableH = MaxValue(1.0f, height - kOverlayUiMargin * 2.0f);
        float panelW = ClampValue(width * 0.32f, 280.0f, 420.0f);
        panelW = MinValue(panelW, MaxValue(180.0f, usableW));
        const float panelH = MinValue(usableH, MaxValue(320.0f, height * 0.78f));
        const float tabW = MinValue(panelW, 206.0f);
        const float baseLeft = width - kOverlayUiMargin - panelW;
        const float baseTop = kOverlayUiMargin;
        const float left = ClampValue(
            baseLeft + m_notificationHistoryOffsetX,
            m_notificationHistoryCollapsed
                ? kOverlayUiMargin - (panelW - tabW)
                : kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - panelW));
        const float top = ClampValue(
            baseTop + m_notificationHistoryOffsetY,
            kOverlayUiMargin,
            MaxValue(
                kOverlayUiMargin,
                height - kOverlayUiMargin -
                    (m_notificationHistoryCollapsed ? 48.0f : panelH)));
        m_notificationHistoryOffsetX = left - baseLeft;
        m_notificationHistoryOffsetY = top - baseTop;
    }

    void ClampToolbarPanelOffsets(const ViewState& view)
    {
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float panelW = kMapControlsWidth;
        const float panelH = kMapControlsHeight;
        const float baseLeft = 18.0f;
        const float baseTop = 18.0f;
        const float left = ClampValue(
            baseLeft + m_toolbarPanelOffsetX,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - panelW));
        const float top = ClampValue(
            baseTop + m_toolbarPanelOffsetY,
            kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, height - kOverlayUiMargin - panelH));
        m_toolbarPanelOffsetX = left - baseLeft;
        m_toolbarPanelOffsetY = top - baseTop;
    }

    static std::wstring ChatPositionKey(std::wstring position)
    {
        position = ToLower(Trim(position));
        if (position == L"admin")
            return L"administrator";
        if (position == L"supervisor" || position == L"sup")
            return L"supervisor";
        if (position == L"manager" || position == L"mgr")
            return L"manager";
        if (position == L"erc")
            return L"erc";
        return position;
    }

    std::wstring ChatRolePrefixText(const ChatMessage& msg) const
    {
        const std::wstring role = ChatPositionKey(msg.position);
        if (role == L"administrator")
            return L"[ADM]";
        if (role == L"supervisor")
            return L"[SUP]";
        if (role == L"manager")
            return L"[MGR]";
        if (role == L"erc")
            return L"[ERC]";
        return L"";
    }

    ID2D1Brush* ChatRoleBrush(const ChatMessage& msg) const
    {
        const std::wstring role = ChatPositionKey(msg.position);
        if (role == L"administrator")
            return m_severeBrush.Get();
        if (role == L"supervisor")
            return m_moderateBrush.Get();
        if (role == L"manager")
            return m_weatherSystemBrush.Get();
        return m_overlayUi.TextBrush();
    }

    ID2D1Brush* UserRoleBrush(const OnlineUser& user) const
    {
        ChatMessage msg;
        msg.position = user.position;
        return ChatRoleBrush(msg);
    }

    std::wstring UserRolePrefixText(const OnlineUser& user) const
    {
        ChatMessage msg;
        msg.position = user.position;
        return ChatRolePrefixText(msg);
    }

    std::wstring UserDisplayText(const OnlineUser& user) const
    {
        std::wstring name = user.displayName.empty() ? user.username : user.displayName;
        if (name.empty())
            name = L"Unknown";

        std::wstring text = name;
        if (!user.pod.empty())
            text += L" - " + user.pod;
        return text;
    }

    size_t PrivateMessageUnreadCount(const OnlineUser& user) const
    {
        const std::wstring username = ToLower(Trim(user.username));
        const auto it = m_privateMessageUnreadCounts.find(username);
        return it == m_privateMessageUnreadCounts.end() ? 0 : it->second;
    }

    static std::wstring PrivateMessageUnreadBadgeText(size_t count)
    {
        return count > 99 ? L"99+" : std::to_wstring(count);
    }

    struct UsersPanelEntry
    {
        OnlineUser user;
        bool online = false;
    };

    std::vector<UsersPanelEntry> UsersPanelEntries() const
    {
        std::vector<UsersPanelEntry> entries;
        entries.reserve(m_onlineUsers.size() + 4);
        std::unordered_set<std::wstring> seen;

        for (const OnlineUser& user : m_onlineUsers) {
            const std::wstring key = ToLower(Trim(user.username));
            if (key.empty() || !seen.insert(key).second)
                continue;
            entries.push_back({ user, true });
        }

        auto addOffline = [&](OnlineUser user) {
            const std::wstring key = ToLower(Trim(user.username));
            if (key.empty() || !seen.insert(key).second)
                return;
            user.lastSeen = L"Offline";
            entries.push_back({ std::move(user), false });
        };

        if (m_privateChatVisible)
            addOffline(m_privateChatUser);

        for (const auto& [username, unreadCount] : m_privateMessageUnreadCounts) {
            if (unreadCount == 0 || username.empty() || seen.contains(username))
                continue;

            OnlineUser peer;
            peer.username = username;
            for (auto it = m_privateMessages.rbegin(); it != m_privateMessages.rend(); ++it) {
                if (ToLower(Trim(it->senderUsername)) == username) {
                    peer.username = it->senderUsername;
                    peer.displayName = it->senderDisplayName;
                    peer.position = it->senderPosition;
                    break;
                }
                if (ToLower(Trim(it->recipientUsername)) == username) {
                    peer.username = it->recipientUsername;
                    peer.displayName = it->recipientDisplayName;
                    peer.position = it->recipientPosition;
                    break;
                }
            }
            addOffline(std::move(peer));
        }

        return entries;
    }

    static float OfflineUsersHeaderHeight()
    {
        return 27.0f;
    }

    bool HitUsersPanelInterface(int x, int y) const
    {
        const UsersPanelLayout layout = BuildUsersPanelLayout(BuildViewState());
        if (!layout.hasPanel)
            return false;
        const D2D1_RECT_F toggleRect = layout.progress <= 0.04f
            ? layout.collapsedToggleRect
            : layout.toggleRect;
        if (PointInRect(x, y, toggleRect))
            return true;
        if (layout.progress <= 0.04f)
            return PointInRect(x, y, layout.collapsedRect);
        return layout.progress > 0.04f && PointInRect(x, y, layout.panelRect);
    }

    bool HandleUsersPanelPointerDown(int x, int y)
    {
        const UsersPanelLayout layout = BuildUsersPanelLayout(BuildViewState());
        if (!layout.hasPanel)
            return false;

        const D2D1_RECT_F toggleRect = layout.progress <= 0.04f
            ? layout.collapsedToggleRect
            : layout.toggleRect;
        if (PointInRect(x, y, toggleRect)) {
            ClearOverlayInputFocus();
            m_usersPanelCollapsed = !m_usersPanelCollapsed;
            ClampUsersPanelOffsets(BuildViewState());
            StartUsersPanelAnimation(m_usersPanelCollapsed ? 0.0f : 1.0f);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return true;
        }

        if (layout.progress <= 0.04f && PointInRect(x, y, layout.collapsedDragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingUsersPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        if (layout.progress > 0.04f && PointInRect(x, y, layout.closeRect)) {
            ClearOverlayInputFocus();
            if (m_onPanelClose)
                m_onPanelClose(L"users");
            Invalidate();
            return true;
        }

        if (layout.progress > 0.04f && PointInRect(x, y, layout.dragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingUsersPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        if (layout.progress > 0.04f && PointInRect(x, y, layout.panelRect)) {
            ClearOverlayInputFocus();
            return true;
        }

        return false;
    }

    bool OnlineUserIndexAtPoint(int x, int y, size_t& indexOut) const
    {
        const UsersPanelLayout layout = BuildUsersPanelLayout(BuildViewState());
        if (!layout.hasPanel || layout.progress <= 0.04f || !PointInRect(x, y, layout.contentRect))
            return false;

        const std::vector<UsersPanelEntry> entries = UsersPanelEntries();
        const size_t onlineCount = static_cast<size_t>(std::count_if(
            entries.begin(), entries.end(), [](const UsersPanelEntry& entry) { return entry.online; }));
        const float contentW = MaxValue(1.0f, layout.contentRect.right - layout.contentRect.left);
        float rowY = layout.contentRect.top + 4.0f;
        for (size_t i = 0; i < entries.size(); ++i) {
            if (i == onlineCount)
                rowY += OfflineUsersHeaderHeight();
            const OnlineUser& user = entries[i].user;
            const std::wstring prefix = UserRolePrefixText(user);
            const std::wstring display = UserDisplayText(user);
            const bool unread = PrivateMessageUnreadCount(user) > 0;
            const float badgeReserve = unread ? 42.0f : 0.0f;
            const float prefixW = prefix.empty()
                ? 0.0f
                : m_overlayUi.MeasureTextWidth(prefix + L" ", m_overlayUi.BodyFormat(), contentW);
            const float bodyW = MaxValue(1.0f, contentW - prefixW - badgeReserve);
            const float bodyH = MaxValue(18.0f, m_overlayUi.MeasureTextHeight(display, m_overlayUi.BodyFormat(), bodyW));
            const std::wstring sub = user.position.empty()
                ? user.lastSeen
                : user.position + (user.lastSeen.empty() ? L"" : L" - " + user.lastSeen);
            const float subH = sub.empty()
                ? 0.0f
                : MaxValue(14.0f, m_overlayUi.MeasureTextHeight(sub, m_overlayUi.SmallFormat(), contentW - badgeReserve));
            const float rowH = bodyH + (subH > 0.0f ? subH + 3.0f : 0.0f) + 10.0f;
            if (static_cast<float>(y) >= rowY && static_cast<float>(y) <= rowY + rowH) {
                indexOut = i;
                return true;
            }
            rowY += rowH;
        }
        return false;
    }

    bool HandleUserContextRightClick(int x, int y)
    {
        if (!m_onUserAction)
            return false;
        EnsureDeviceResources();
        if (!m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return false;

        size_t index = static_cast<size_t>(-1);
        if (!OnlineUserIndexAtPoint(x, y, index))
            return false;

        HideOverlayContextMenus();
        m_userContextMenuVisible = true;
        m_userContextMenuIndex = index;
        m_userContextMenuRect = BuildOverlayContextMenuRect(x, y, 172.0f, 116.0f);
        ClearOverlayInputFocus();
        Invalidate();
        return true;
    }

    void DrawUsersPanel(const ViewState& view)
    {
        if (!m_showUsersPanel || !m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        const UsersPanelLayout layout = BuildUsersPanelLayout(view);
        if (!layout.hasPanel)
            return;

        const D2D1_RECT_F toggleRect = layout.progress <= 0.04f
            ? layout.collapsedToggleRect
            : layout.toggleRect;
        const OverlayButton toggleButton = MakeOverlayButton(m_usersPanelCollapsed ? L">" : L"<", toggleRect);
        if (layout.progress <= 0.04f) {
            m_overlayUi.DrawGlassPanel(layout.collapsedRect, 10.0f);
            m_overlayUi.DrawLabel(L"Users", m_overlayUi.TitleFormat(),
                D2D1::RectF(
                    layout.collapsedRect.left + 12.0f,
                    layout.collapsedRect.top + 11.0f,
                    layout.collapsedToggleRect.left - 6.0f,
                    layout.collapsedRect.bottom - 7.0f));
            m_overlayUi.DrawButton(toggleButton);
            return;
        }

        if (layout.panelRect.right - layout.panelRect.left < 160.0f ||
            layout.panelRect.bottom - layout.panelRect.top < 150.0f)
        {
            return;
        }

        m_overlayUi.DrawGlassPanel(layout.panelRect, 12.0f);
        m_overlayUi.DrawButton(toggleButton);
        m_overlayUi.DrawButton(MakeOverlayButton(L"X", layout.closeRect));

        D2D1_RECT_F titleRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding - 1.0f,
            layout.toggleRect.left - kOverlayTogglePadding,
            layout.panelRect.top + kOverlayUiPadding + 22.0f);
        m_overlayUi.DrawLabel(L"Users", m_overlayUi.TitleFormat(), titleRect);

        const std::vector<UsersPanelEntry> entries = UsersPanelEntries();
        const size_t onlineCount = static_cast<size_t>(std::count_if(
            entries.begin(), entries.end(), [](const UsersPanelEntry& entry) { return entry.online; }));
        const size_t offlineCount = entries.size() - onlineCount;
        std::wstring countText = onlineCount == 0
            ? L"No online users"
            : std::to_wstring(onlineCount) + L" online";
        if (m_onlineUsersStale)
            countText = onlineCount == 0 ? L"Online status unavailable - retrying" : L"Reconnecting - last known users";
        else if (offlineCount > 0)
            countText += L", " + std::to_wstring(offlineCount) + L" offline";
        D2D1_RECT_F countRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding + 23.0f,
            layout.panelRect.right - kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding + 43.0f);
        m_overlayUi.DrawLabel(countText, m_overlayUi.SmallFormat(), countRect, m_overlayUi.MutedTextBrush());
        m_overlayUi.DrawSeparator(layout.panelRect.left + kOverlayUiPadding, layout.panelRect.right - kOverlayUiPadding, layout.panelRect.top + 52.0f);

        D2D1_RECT_F usersContentClip = layout.contentRect;
        usersContentClip.left = layout.panelRect.left + 1.0f;
        m_rt->PushAxisAlignedClip(usersContentClip, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        if (entries.empty()) {
            D2D1_RECT_F emptyRect = D2D1::RectF(layout.contentRect.left, layout.contentRect.top + 6.0f, layout.contentRect.right, layout.contentRect.top + 42.0f);
            m_overlayUi.DrawLabel(
                m_onlineUsersStale ? L"Waiting for the server..." : L"No online users or private chats.",
                m_overlayUi.BodyFormat(), emptyRect, m_overlayUi.MutedTextBrush());
        }
        else {
            const float contentW = MaxValue(1.0f, layout.contentRect.right - layout.contentRect.left);
            float y = layout.contentRect.top + 4.0f;
            for (size_t i = 0; i < entries.size(); ++i) {
                if (i == onlineCount) {
                    m_overlayUi.DrawSeparator(layout.contentRect.left, layout.contentRect.right, y + 2.0f);
                    m_overlayUi.DrawLabel(
                        L"Offline",
                        m_overlayUi.SmallFormat(),
                        D2D1::RectF(layout.contentRect.left, y + 7.0f, layout.contentRect.right, y + 24.0f),
                        m_overlayUi.MutedTextBrush());
                    y += OfflineUsersHeaderHeight();
                }
                if (y > layout.contentRect.bottom - 10.0f)
                    break;

                const OnlineUser& user = entries[i].user;
                const std::wstring prefix = UserRolePrefixText(user);
                const std::wstring display = UserDisplayText(user);
                const size_t unreadCount = PrivateMessageUnreadCount(user);
                const float badgeReserve = unreadCount > 0 ? 42.0f : 0.0f;
                const float prefixW = prefix.empty()
                    ? 0.0f
                    : m_overlayUi.MeasureTextWidth(prefix + L" ", m_overlayUi.BodyFormat(), contentW);
                const float bodyW = MaxValue(1.0f, contentW - prefixW - badgeReserve);
                const float bodyH = MaxValue(18.0f, m_overlayUi.MeasureTextHeight(display, m_overlayUi.BodyFormat(), bodyW));
                const std::wstring sub = user.position.empty()
                    ? user.lastSeen
                    : user.position + (user.lastSeen.empty() ? L"" : L" - " + user.lastSeen);
                const float subH = sub.empty()
                    ? 0.0f
                    : MaxValue(14.0f, m_overlayUi.MeasureTextHeight(sub, m_overlayUi.SmallFormat(), contentW - badgeReserve));
                const float rowH = bodyH + (subH > 0.0f ? subH + 3.0f : 0.0f) + 10.0f;

                if (unreadCount > 0 && m_privateUnreadBrush && m_privateUnreadFillBrush) {
                    const ULONGLONG now = GetTickCount64();
                    const bool pulsing = now < m_privateUnreadPulseUntilMs;
                    const float wave = pulsing
                        ? 0.5f + 0.5f * static_cast<float>(std::sin(static_cast<double>(now) / 145.0))
                        : 0.45f;
                    const D2D1_RECT_F highlightRect = D2D1::RectF(
                        layout.contentRect.left - 9.0f,
                        y - 3.0f,
                        layout.contentRect.right - 1.5f,
                        y + rowH - 3.0f);
                    const D2D1_ROUNDED_RECT rounded = D2D1::RoundedRect(highlightRect, 6.0f, 6.0f);
                    m_privateUnreadFillBrush->SetOpacity(0.55f + wave * 0.35f);
                    m_privateUnreadBrush->SetOpacity(0.72f + wave * 0.28f);
                    m_rt->FillRoundedRectangle(rounded, m_privateUnreadFillBrush.Get());
                    m_rt->DrawRoundedRectangle(rounded, m_privateUnreadBrush.Get(), 1.2f + wave * 0.8f);
                    const D2D1_RECT_F rail = D2D1::RectF(
                        highlightRect.left + 1.0f,
                        highlightRect.top + 5.0f,
                        layout.contentRect.left - 1.0f,
                        highlightRect.bottom - 5.0f);
                    m_rt->FillRoundedRectangle(D2D1::RoundedRect(rail, 3.5f, 3.5f), m_privateUnreadBrush.Get());
                    m_privateUnreadFillBrush->SetOpacity(1.0f);
                    m_privateUnreadBrush->SetOpacity(1.0f);
                }

                const float textLeft = layout.contentRect.left;
                D2D1_RECT_F prefixRect = D2D1::RectF(textLeft, y, textLeft + prefixW, y + bodyH + 2.0f);
                D2D1_RECT_F bodyRect = D2D1::RectF(textLeft + prefixW, y, layout.contentRect.right - badgeReserve, y + bodyH + 2.0f);
                if (!prefix.empty())
                    m_overlayUi.DrawLabel(prefix, m_overlayUi.BodyFormat(), prefixRect, UserRoleBrush(user));
                m_overlayUi.DrawLabel(display, m_overlayUi.BodyFormat(), bodyRect);
                if (!sub.empty()) {
                    D2D1_RECT_F subRect = D2D1::RectF(textLeft, y + bodyH + 3.0f, layout.contentRect.right - badgeReserve, y + bodyH + subH + 5.0f);
                    m_overlayUi.DrawLabel(sub, m_overlayUi.SmallFormat(), subRect, m_overlayUi.MutedTextBrush());
                }

                if (unreadCount > 0 && m_privateUnreadBrush) {
                    const std::wstring badgeText = PrivateMessageUnreadBadgeText(unreadCount);
                    const float badgeW = unreadCount > 99 ? 34.0f : 28.0f;
                    const D2D1_RECT_F badgeRect = D2D1::RectF(
                        layout.contentRect.right - badgeW - 4.0f,
                        y + 1.0f,
                        layout.contentRect.right - 4.0f,
                        y + 23.0f);
                    m_rt->FillRoundedRectangle(D2D1::RoundedRect(badgeRect, 10.0f, 10.0f), m_privateUnreadBrush.Get());
                    IDWriteTextFormat* badgeFormat = m_overlayUi.SmallFormat();
                    badgeFormat->SetTextAlignment(DWRITE_TEXT_ALIGNMENT_CENTER);
                    badgeFormat->SetParagraphAlignment(DWRITE_PARAGRAPH_ALIGNMENT_CENTER);
                    m_overlayUi.DrawLabel(badgeText, badgeFormat, badgeRect, m_overlayUi.TextBrush());
                    badgeFormat->SetTextAlignment(DWRITE_TEXT_ALIGNMENT_LEADING);
                    badgeFormat->SetParagraphAlignment(DWRITE_PARAGRAPH_ALIGNMENT_NEAR);
                }

                m_overlayUi.DrawSeparator(layout.contentRect.left, layout.contentRect.right, y + rowH - 4.0f);
                y += rowH;
            }
        }
        m_rt->PopAxisAlignedClip();
    }

    std::wstring PrivateChatTitle() const
    {
        std::wstring name = m_privateChatUser.displayName.empty() ? m_privateChatUser.username : m_privateChatUser.displayName;
        if (name.empty())
            name = L"User";
        return L"Private Chat - " + name;
    }

    bool PrivateMessageMatchesOpenChat(const PrivateMessage& message) const
    {
        const std::wstring peer = ToLower(Trim(m_privateChatUser.username));
        if (peer.empty())
            return false;
        return ToLower(Trim(message.senderUsername)) == peer ||
            ToLower(Trim(message.recipientUsername)) == peer;
    }

    ChatMessage PrivateMessageRoleProbe(const PrivateMessage& message) const
    {
        ChatMessage probe;
        probe.position = message.senderPosition;
        return probe;
    }

    std::wstring PrivateMessageTimestampText(const PrivateMessage& message) const
    {
        return message.timestamp.empty() ? L"" : L"[" + message.timestamp + L"] ";
    }

    std::wstring PrivateMessageBodyText(const PrivateMessage& message) const
    {
        std::wstring sender = message.senderDisplayName.empty() ? message.senderUsername : message.senderDisplayName;
        if (sender.empty())
            sender = L"User";
        return sender + L": " + message.text;
    }

    float PrivateMessageHeight(const PrivateMessage& message, float contentW) const
    {
        const ChatMessage roleProbe = PrivateMessageRoleProbe(message);
        const std::wstring timestamp = PrivateMessageTimestampText(message);
        const std::wstring prefix = ChatRolePrefixText(roleProbe);
        const float timestampW = timestamp.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(timestamp, m_overlayUi.BodyFormat(), contentW);
        const float prefixW = prefix.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(prefix + L" ", m_overlayUi.BodyFormat(), contentW);
        const float bodyW = MaxValue(1.0f, contentW - timestampW - prefixW);
        return MaxValue(18.0f, m_overlayUi.MeasureTextHeight(PrivateMessageBodyText(message), m_overlayUi.BodyFormat(), bodyW));
    }

    void DrawPrivateMessageLine(const PrivateMessage& message, const D2D1_RECT_F& rect, float contentW)
    {
        const ChatMessage roleProbe = PrivateMessageRoleProbe(message);
        const std::wstring timestamp = PrivateMessageTimestampText(message);
        const std::wstring prefix = ChatRolePrefixText(roleProbe);
        const float timestampW = timestamp.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(timestamp, m_overlayUi.BodyFormat(), contentW);
        const float prefixW = prefix.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(prefix + L" ", m_overlayUi.BodyFormat(), contentW);

        float left = rect.left;
        if (!timestamp.empty()) {
            m_overlayUi.DrawLabel(
                timestamp,
                m_overlayUi.BodyFormat(),
                D2D1::RectF(left, rect.top, left + timestampW, rect.bottom),
                m_overlayUi.MutedTextBrush());
            left += timestampW;
        }
        if (!prefix.empty()) {
            m_overlayUi.DrawLabel(
                prefix,
                m_overlayUi.BodyFormat(),
                D2D1::RectF(left, rect.top, left + prefixW, rect.bottom),
                ChatRoleBrush(roleProbe));
            left += prefixW;
        }
        m_overlayUi.DrawLabel(
            PrivateMessageBodyText(message),
            m_overlayUi.BodyFormat(),
            D2D1::RectF(left, rect.top, rect.right, rect.bottom));
    }

    bool HitPrivateChatInterface(int x, int y) const
    {
        const PrivateChatLayout layout = BuildPrivateChatLayout(BuildViewState());
        return layout.hasPanel && PointInRect(x, y, layout.panelRect);
    }

    void SubmitPrivateChatDraft()
    {
        std::wstring text = Trim(m_privateChatDraft);
        if (text.empty() || m_privateChatUser.username.empty())
            return;

        m_privateChatDraft.clear();
        if (m_onPrivateChatSend)
            m_onPrivateChatSend(m_privateChatUser.username, text);
        Invalidate();
    }

    bool HandlePrivateChatPointerDown(int x, int y)
    {
        const PrivateChatLayout layout = BuildPrivateChatLayout(BuildViewState());
        if (!layout.hasPanel || !PointInRect(x, y, layout.panelRect))
            return false;

        if (PointInRect(x, y, layout.closeRect)) {
            const std::wstring username = m_privateChatUser.username;
            m_privateChatVisible = false;
            m_privateChatDraft.clear();
            ClearOverlayInputFocus();
            if (m_onPrivateChatState)
                m_onPrivateChatState(username, false);
            Invalidate();
            return true;
        }

        if (PointInRect(x, y, layout.dragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingPrivateChatPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        if (PointInRect(x, y, layout.sendRect)) {
            SubmitPrivateChatDraft();
            SetOverlayInputFocus(OverlayInputFocus::PrivateChat);
            return true;
        }

        SetOverlayInputFocus(PointInRect(x, y, layout.inputRect) ? OverlayInputFocus::PrivateChat : OverlayInputFocus::None);
        Invalidate();
        return true;
    }

    bool HandlePrivateChatKeyDown(WPARAM key)
    {
        if (!m_privateChatInputFocused)
            return false;

        if (key == VK_RETURN) {
            SubmitPrivateChatDraft();
            return true;
        }
        if (key == VK_BACK) {
            if (!m_privateChatDraft.empty())
                m_privateChatDraft.pop_back();
            Invalidate();
            return true;
        }
        if (key == VK_ESCAPE) {
            ClearOverlayInputFocus();
            Invalidate();
            return true;
        }
        return false;
    }

    bool HandlePrivateChatChar(WPARAM ch)
    {
        if (!m_privateChatInputFocused)
            return false;

        if (ch == L'\r' || ch == L'\n' || ch == 8 || ch == 27)
            return true;

        if (ch >= 32 && ch != 127 && m_privateChatDraft.size() < 512) {
            m_privateChatDraft.push_back(static_cast<wchar_t>(ch));
            Invalidate();
        }
        return true;
    }

    void DrawPrivateChat(const ViewState& view)
    {
        if (!m_privateChatVisible || !m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        const PrivateChatLayout layout = BuildPrivateChatLayout(view);
        if (!layout.hasPanel)
            return;

        m_overlayUi.DrawGlassPanel(layout.panelRect, 12.0f);
        m_overlayUi.DrawButton(MakeOverlayButton(L"X", layout.closeRect));

        D2D1_RECT_F titleRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding - 1.0f,
            layout.closeRect.left - 8.0f,
            layout.panelRect.top + kOverlayUiPadding + 23.0f);
        m_overlayUi.DrawLabel(PrivateChatTitle(), m_overlayUi.TitleFormat(), titleRect);
        m_overlayUi.DrawSeparator(layout.panelRect.left + kOverlayUiPadding, layout.panelRect.right - kOverlayUiPadding, layout.panelRect.top + 50.0f);

        const float contentW = MaxValue(1.0f, layout.contentRect.right - layout.contentRect.left);
        m_rt->PushAxisAlignedClip(layout.contentRect, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        float y = layout.contentRect.bottom;
        bool any = false;
        for (auto it = m_privateMessages.rbegin(); it != m_privateMessages.rend(); ++it) {
            if (!PrivateMessageMatchesOpenChat(*it))
                continue;
            any = true;
            const float lineH = PrivateMessageHeight(*it, contentW);
            y -= lineH + 7.0f;
            if (y < layout.contentRect.top)
                break;

            D2D1_RECT_F lineRect = D2D1::RectF(layout.contentRect.left, y, layout.contentRect.right, y + lineH + 2.0f);
            DrawPrivateMessageLine(*it, lineRect, contentW);
        }
        if (!any) {
            D2D1_RECT_F emptyRect = D2D1::RectF(layout.contentRect.left, layout.contentRect.top + 6.0f, layout.contentRect.right, layout.contentRect.top + 40.0f);
            m_overlayUi.DrawLabel(L"No private messages yet.", m_overlayUi.BodyFormat(), emptyRect, m_overlayUi.MutedTextBrush());
        }
        m_rt->PopAxisAlignedClip();

        OverlayTextBox input;
        input.text = m_privateChatInputFocused && (GetTickCount64() / 550) % 2 == 0
            ? m_privateChatDraft + L"|"
            : m_privateChatDraft;
        input.placeholder = L"Private message...";
        input.bounds = layout.inputRect;
        input.focused = m_privateChatInputFocused;
        m_overlayUi.DrawTextBox(input);
        m_overlayUi.DrawButton(MakeOverlayButton(L"Send", layout.sendRect, !Trim(m_privateChatDraft).empty()));
    }

    std::wstring ChatTimestampText(const ChatMessage& msg) const
    {
        if (!msg.timestamp.empty())
            return L"[" + msg.timestamp + L"] ";
        return L"";
    }

    std::wstring FormatChatLineBody(const ChatMessage& msg) const
    {
        std::wstring line;
        if (!msg.author.empty())
            line += msg.author + L": ";
        line += msg.text;
        return line;
    }

    std::wstring ExtractExternalLink(const std::wstring& text) const
    {
        static const std::wregex linkRegex(LR"(\bhttps?://[^\s<>"']+)", std::regex_constants::icase);
        std::wsmatch match;
        if (!std::regex_search(text, match, linkRegex))
            return L"";

        std::wstring url = match.str(0);
        while (!url.empty() && std::wstring(L".,;:!?)]}\"'").find(url.back()) != std::wstring::npos)
            url.pop_back();
        return url;
    }

    float ChatMessageHeight(const ChatMessage& msg, float contentW) const
    {
        const std::wstring timestamp = ChatTimestampText(msg);
        const std::wstring prefix = ChatRolePrefixText(msg);
        const float timestampW = timestamp.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(timestamp, m_overlayUi.BodyFormat(), contentW);
        const float prefixW = prefix.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(prefix + L" ", m_overlayUi.BodyFormat(), contentW);
        const float bodyW = MaxValue(1.0f, contentW - timestampW - prefixW);
        const float bodyH = m_overlayUi.MeasureTextHeight(FormatChatLineBody(msg), m_overlayUi.BodyFormat(), bodyW);
        return MaxValue(18.0f, bodyH);
    }

    void DrawChatMessageLine(const ChatMessage& msg, const D2D1_RECT_F& rect, float contentW)
    {
        const std::wstring timestamp = ChatTimestampText(msg);
        const std::wstring prefix = ChatRolePrefixText(msg);
        const std::wstring body = FormatChatLineBody(msg);
        const bool hasLink = !ExtractExternalLink(msg.text).empty();
        const float timestampW = timestamp.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(timestamp, m_overlayUi.BodyFormat(), contentW);
        const float prefixW = prefix.empty()
            ? 0.0f
            : m_overlayUi.MeasureTextWidth(prefix + L" ", m_overlayUi.BodyFormat(), contentW);

        if (!timestamp.empty()) {
            D2D1_RECT_F timestampRect = D2D1::RectF(rect.left, rect.top, MinValue(rect.right, rect.left + timestampW), rect.bottom);
            m_overlayUi.DrawLabel(timestamp, m_overlayUi.BodyFormat(), timestampRect, m_overlayUi.MutedTextBrush());
        }

        if (!prefix.empty()) {
            D2D1_RECT_F prefixRect = D2D1::RectF(rect.left + timestampW, rect.top, MinValue(rect.right, rect.left + timestampW + prefixW), rect.bottom);
            m_overlayUi.DrawLabel(prefix, m_overlayUi.BodyFormat(), prefixRect, ChatRoleBrush(msg));
        }

        D2D1_RECT_F bodyRect = D2D1::RectF(rect.left + timestampW + prefixW, rect.top, rect.right, rect.bottom);
        m_overlayUi.DrawLabel(body, m_overlayUi.BodyFormat(), bodyRect, hasLink ? m_overlayUi.AccentBrush() : m_overlayUi.TextBrush());
    }

    bool TryOpenResponderChatLinkAt(int x, int y, const ResponderChatLayout& layout)
    {
        if (!PointInRect(x, y, layout.contentRect))
            return false;

        const float contentW = MaxValue(1.0f, layout.contentRect.right - layout.contentRect.left);
        float rowY = layout.contentRect.bottom;
        for (auto it = m_chatMessages.rbegin(); it != m_chatMessages.rend(); ++it) {
            const float lineH = ChatMessageHeight(*it, contentW);
            rowY -= lineH + 6.0f;
            if (rowY < layout.contentRect.top)
                break;
            D2D1_RECT_F lineRect = D2D1::RectF(layout.contentRect.left, rowY, layout.contentRect.right, rowY + lineH + 2.0f);
            if (PointInRect(x, y, lineRect)) {
                const std::wstring url = ExtractExternalLink(it->text);
                if (!url.empty()) {
                    ShellExecuteW(m_hwnd, L"open", url.c_str(), nullptr, nullptr, SW_SHOWNORMAL);
                    return true;
                }
                return false;
            }
        }
        return false;
    }

    bool ChatMessageIndexAtPoint(int x, int y, size_t& indexOut) const
    {
        const ResponderChatLayout layout = BuildResponderChatLayout(BuildViewState());
        if (layout.progress <= 0.04f || !PointInRect(x, y, layout.contentRect))
            return false;

        const float contentW = MaxValue(1.0f, layout.contentRect.right - layout.contentRect.left);
        float rowY = layout.contentRect.bottom;
        for (size_t reverseIndex = 0; reverseIndex < m_chatMessages.size(); ++reverseIndex) {
            const size_t index = m_chatMessages.size() - 1 - reverseIndex;
            const ChatMessage& message = m_chatMessages[index];
            const float lineH = ChatMessageHeight(message, contentW);
            rowY -= lineH + 6.0f;
            if (rowY < layout.contentRect.top)
                break;
            const D2D1_RECT_F lineRect = D2D1::RectF(layout.contentRect.left, rowY, layout.contentRect.right, rowY + lineH + 2.0f);
            if (PointInRect(x, y, lineRect)) {
                indexOut = index;
                return true;
            }
        }
        return false;
    }

    bool HandleChatContextRightClick(int x, int y)
    {
        if (!m_onChatMessageAction)
            return false;
        EnsureDeviceResources();
        if (!m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return false;

        size_t index = static_cast<size_t>(-1);
        if (!ChatMessageIndexAtPoint(x, y, index))
            return false;

        HideOverlayContextMenus();
        m_chatContextMenuVisible = true;
        m_chatContextMenuIndex = index;
        m_chatContextMenuRect = BuildOverlayContextMenuRect(x, y, 132.0f, 42.0f);
        ClearOverlayInputFocus();
        Invalidate();
        return true;
    }

    bool HitResponderChatInterface(int x, int y) const
    {
        const ResponderChatLayout layout = BuildResponderChatLayout(BuildViewState());
        if (PointInRect(x, y, layout.toggleRect))
            return true;
        if (layout.progress <= 0.04f)
            return PointInRect(x, y, layout.collapsedRect);
        return layout.progress > 0.04f && PointInRect(x, y, layout.panelRect);
    }

    void SubmitResponderChatDraft()
    {
        std::wstring text = Trim(m_responderChatDraft);
        if (text.empty())
            return;

        m_responderChatDraft.clear();
        if (m_onChatSend)
            m_onChatSend(text);
        Invalidate();
    }

    bool HandleResponderChatPointerDown(int x, int y)
    {
        const ResponderChatLayout layout = BuildResponderChatLayout(BuildViewState());
        if (PointInRect(x, y, layout.toggleRect)) {
            m_responderChatCollapsed = !m_responderChatCollapsed;
            if (m_responderChatCollapsed)
                ClearOverlayInputFocus();
            ClampResponderChatPanelOffsets(BuildViewState());
            StartResponderChatAnimation(m_responderChatCollapsed ? 0.0f : 1.0f);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return true;
        }

        if (layout.progress <= 0.04f && PointInRect(x, y, layout.collapsedDragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingResponderChatPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        if (layout.progress <= 0.04f || !PointInRect(x, y, layout.panelRect))
            return false;

        if (PointInRect(x, y, layout.clearRect)) {
            ClearOverlayInputFocus();
            if (m_canClearResponderChat && !m_chatMessages.empty() && m_onChatClear)
                m_onChatClear();
            Invalidate();
            return true;
        }

        if (PointInRect(x, y, layout.dragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingResponderChatPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        if (PointInRect(x, y, layout.sendRect)) {
            SubmitResponderChatDraft();
            SetOverlayInputFocus(OverlayInputFocus::ResponderChat);
            return true;
        }

        if (TryOpenResponderChatLinkAt(x, y, layout)) {
            ClearOverlayInputFocus();
            return true;
        }

        SetOverlayInputFocus(PointInRect(x, y, layout.inputRect) ? OverlayInputFocus::ResponderChat : OverlayInputFocus::None);
        Invalidate();
        return true;
    }

    bool HandleResponderChatKeyDown(WPARAM key)
    {
        if (!m_responderChatInputFocused)
            return false;

        if (key == VK_RETURN) {
            SubmitResponderChatDraft();
            return true;
        }
        if (key == VK_BACK) {
            if (!m_responderChatDraft.empty())
                m_responderChatDraft.pop_back();
            Invalidate();
            return true;
        }
        if (key == VK_ESCAPE) {
            ClearOverlayInputFocus();
            Invalidate();
            return true;
        }
        return false;
    }

    bool HandleResponderChatChar(WPARAM ch)
    {
        if (!m_responderChatInputFocused)
            return false;

        if (ch == L'\r' || ch == L'\n' || ch == 8 || ch == 27)
            return true;

        if (ch >= 32 && ch != 127 && m_responderChatDraft.size() < 512) {
            m_responderChatDraft.push_back(static_cast<wchar_t>(ch));
            Invalidate();
        }
        return true;
    }

    void DrawResponderChat(const ViewState& view)
    {
        if (!m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        const ResponderChatLayout layout = BuildResponderChatLayout(view);
        const OverlayButton toggleButton = MakeOverlayButton(m_responderChatCollapsed ? L"^" : L"v", layout.toggleRect);
        if (layout.progress <= 0.04f) {
            m_overlayUi.DrawGlassPanel(layout.collapsedRect, 10.0f);
            m_overlayUi.DrawLabel(L"Responders Chat", m_overlayUi.TitleFormat(),
                D2D1::RectF(
                    layout.toggleRect.right + 8.0f,
                    layout.collapsedRect.top + 8.0f,
                    layout.collapsedRect.right - 12.0f,
                    layout.collapsedRect.bottom - 5.0f));
            m_overlayUi.DrawButton(toggleButton);
            return;
        }

        if (layout.panelRect.right - layout.panelRect.left < 180.0f ||
            layout.panelRect.bottom - layout.panelRect.top < 120.0f)
        {
            return;
        }

        m_overlayUi.DrawGlassPanel(layout.panelRect, 12.0f);
        m_overlayUi.DrawButton(toggleButton);

        D2D1_RECT_F titleRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding + 30.0f,
            layout.panelRect.top + kOverlayUiPadding - 2.0f,
            layout.clearRect.left - 8.0f,
            layout.panelRect.top + kOverlayUiPadding + 22.0f);
        m_overlayUi.DrawLabel(L"Responders Chat", m_overlayUi.TitleFormat(), titleRect);
        if (m_canClearResponderChat)
            m_overlayUi.DrawButton(MakeOverlayButton(L"Clear", layout.clearRect, !m_chatMessages.empty()));

        std::wstring countText = m_chatMessages.empty()
            ? L"No responder messages yet"
            : std::to_wstring(m_chatMessages.size()) + L" responder message(s)";
        D2D1_RECT_F countRect = D2D1::RectF(
            layout.panelRect.left + kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding + 23.0f,
            layout.panelRect.right - kOverlayUiPadding,
            layout.panelRect.top + kOverlayUiPadding + 42.0f);
        m_overlayUi.DrawLabel(countText, m_overlayUi.SmallFormat(), countRect, m_overlayUi.MutedTextBrush());
        m_overlayUi.DrawSeparator(layout.panelRect.left + kOverlayUiPadding, layout.panelRect.right - kOverlayUiPadding, layout.panelRect.top + 50.0f);

        const float contentW = MaxValue(1.0f, layout.contentRect.right - layout.contentRect.left);
        m_rt->PushAxisAlignedClip(layout.contentRect, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        if (m_chatMessages.empty()) {
            D2D1_RECT_F emptyRect = D2D1::RectF(layout.contentRect.left, layout.contentRect.top + 6.0f, layout.contentRect.right, layout.contentRect.top + 34.0f);
            m_overlayUi.DrawLabel(L"No responder messages yet.", m_overlayUi.BodyFormat(), emptyRect, m_overlayUi.MutedTextBrush());
        }
        else {
            float y = layout.contentRect.bottom;
            for (auto it = m_chatMessages.rbegin(); it != m_chatMessages.rend(); ++it) {
                const float lineH = ChatMessageHeight(*it, contentW);
                y -= lineH + 6.0f;
                if (y < layout.contentRect.top)
                    break;
                D2D1_RECT_F lineRect = D2D1::RectF(layout.contentRect.left, y, layout.contentRect.right, y + lineH + 2.0f);
                DrawChatMessageLine(*it, lineRect, contentW);
            }
        }
        m_rt->PopAxisAlignedClip();

        OverlayTextBox input;
        input.text = m_responderChatInputFocused && (GetTickCount64() / 550) % 2 == 0
            ? m_responderChatDraft + L"|"
            : m_responderChatDraft;
        input.placeholder = L"Message local responders...";
        input.bounds = layout.inputRect;
        input.focused = m_responderChatInputFocused;
        m_overlayUi.DrawTextBox(input);

        OverlayButton sendButton = MakeOverlayButton(L"Send", layout.sendRect, !Trim(m_responderChatDraft).empty());
        m_overlayUi.DrawButton(sendButton);
    }

    NotificationLayout BuildNotificationLayout(const ViewState& view) const
    {
        NotificationLayout layout;
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float usableW = MaxValue(1.0f, width - kOverlayUiMargin * 2.0f);
        const float usableH = MaxValue(1.0f, height - kOverlayUiMargin * 2.0f);

        float historyW = 0.0f;
        if (m_showNotificationHistory) {
            historyW = ClampValue(width * 0.32f, 280.0f, 420.0f);
            historyW = MinValue(historyW, MaxValue(180.0f, usableW));
            const float historyH = MinValue(
                usableH,
                MaxValue(320.0f, height * 0.78f));
            const float tabW = MinValue(historyW, 206.0f);
            layout.historyProgress = ClampValue(m_notificationHistoryOpenProgress, 0.0f, 1.0f);
            const float offset = (1.0f - layout.historyProgress) * MaxValue(0.0f, historyW - tabW);
            const float baseLeft = width - kOverlayUiMargin - historyW;
            const float openLeft = ClampValue(
                baseLeft + m_notificationHistoryOffsetX,
                m_notificationHistoryCollapsed
                    ? kOverlayUiMargin - (historyW - tabW)
                    : kOverlayUiMargin,
                MaxValue(kOverlayUiMargin, width - kOverlayUiMargin - historyW));
            const float openTop = ClampValue(
                kOverlayUiMargin + m_notificationHistoryOffsetY,
                kOverlayUiMargin,
                MaxValue(
                    kOverlayUiMargin,
                    height - kOverlayUiMargin -
                        (m_notificationHistoryCollapsed ? 48.0f : historyH)));
            layout.historyRect = D2D1::RectF(
                openLeft + offset,
                openTop,
                openLeft + historyW + offset,
                openTop + historyH);
            layout.historyToggleRect = D2D1::RectF(
                layout.historyRect.left + kOverlayTogglePadding,
                layout.historyRect.top + 12.0f,
                layout.historyRect.left + kOverlayTogglePadding + kOverlayToggleSize,
                layout.historyRect.top + 12.0f + kOverlayToggleSize);
            layout.historyCollapsedRect = D2D1::RectF(
                layout.historyRect.left,
                layout.historyRect.top,
                layout.historyRect.left + tabW,
                layout.historyRect.top + 48.0f);
            layout.historyCollapsedDragRect = D2D1::RectF(
                layout.historyToggleRect.right + 6.0f,
                layout.historyCollapsedRect.top,
                layout.historyCollapsedRect.right - 10.0f,
                layout.historyCollapsedRect.bottom);
            layout.historyDragRect = D2D1::RectF(
                layout.historyToggleRect.right + 6.0f,
                layout.historyRect.top,
                NotificationHistoryClearRect(layout.historyRect).left - 8.0f,
                layout.historyRect.top + 48.0f);
            const ResponderChatLayout chatLayout = BuildResponderChatLayout(view);
            if (chatLayout.progress > 0.04f && RectsOverlap(layout.historyRect, chatLayout.panelRect)) {
                const float clippedBottom = chatLayout.panelRect.top - kOverlayUiGap;
                if (clippedBottom > layout.historyRect.top + 120.0f)
                    layout.historyRect.bottom = MinValue(layout.historyRect.bottom, clippedBottom);
            }
            layout.hasHistory = true;
        }

        const float bannerRight = layout.hasHistory
            ? MaxValue(kOverlayUiMargin + 180.0f, layout.historyRect.left - kOverlayUiGap)
            : width - kOverlayUiMargin;
        layout.bannerRect = D2D1::RectF(
            kOverlayUiMargin,
            kOverlayUiMargin,
            MinValue(width - kOverlayUiMargin, bannerRight),
            kOverlayUiMargin + 72.0f);

        return layout;
    }

    D2D1_RECT_F NotificationHistoryContentRect(const D2D1_RECT_F& panelRect) const
    {
        return D2D1::RectF(
            panelRect.left + kOverlayUiPadding,
            panelRect.top + 58.0f,
            panelRect.right - kOverlayUiPadding - 10.0f,
            panelRect.bottom - kOverlayUiPadding);
    }

    D2D1_RECT_F NotificationHistoryScrollTrackRect(const D2D1_RECT_F& panelRect) const
    {
        const D2D1_RECT_F contentRect = NotificationHistoryContentRect(panelRect);
        return D2D1::RectF(panelRect.right - 12.0f, contentRect.top, panelRect.right - 7.0f, contentRect.bottom);
    }

    D2D1_RECT_F NotificationHistoryClearRect(const D2D1_RECT_F& panelRect) const
    {
        return D2D1::RectF(
            panelRect.right - kOverlayUiPadding - 102.0f,
            panelRect.top + kOverlayUiPadding - 2.0f,
            panelRect.right - kOverlayUiPadding - 32.0f,
            panelRect.top + kOverlayUiPadding + 25.0f);
    }

    D2D1_RECT_F NotificationHistoryCloseRect(const D2D1_RECT_F& panelRect) const
    {
        return D2D1::RectF(
            panelRect.right - kOverlayUiPadding - 24.0f,
            panelRect.top + kOverlayUiPadding - 1.0f,
            panelRect.right - kOverlayUiPadding,
            panelRect.top + kOverlayUiPadding + 23.0f);
    }

    static std::vector<std::wstring> NotificationBodyLines(const std::wstring& body)
    {
        std::vector<std::wstring> lines;
        std::wstring current;
        for (wchar_t ch : body) {
            if (ch == L'\r')
                continue;
            if (ch == L'\n') {
                lines.push_back(current);
                current.clear();
                continue;
            }
            current.push_back(ch);
        }
        if (!current.empty() || lines.empty())
            lines.push_back(current);
        return lines;
    }

    float NotificationTimestampHeight(const AppNotification& notification, float width) const
    {
        return notification.timestamp.empty()
            ? 0.0f
            : MaxValue(14.0f, m_overlayUi.MeasureTextHeight(notification.timestamp, m_overlayUi.SmallFormat(), width));
    }

    float NotificationTitleHeight(const AppNotification& notification, float width) const
    {
        return MaxValue(18.0f, m_overlayUi.MeasureTextHeight(notification.title, m_overlayUi.TitleFormat(), width));
    }

    float NotificationBodyLineHeight(const std::wstring& line, float width) const
    {
        return MaxValue(18.0f, m_overlayUi.MeasureTextHeight(line.empty() ? L" " : line, m_overlayUi.BodyFormat(), width));
    }

    float NotificationBodyHeight(const AppNotification& notification, float width) const
    {
        if (notification.body.empty())
            return 0.0f;

        float height = 0.0f;
        const std::vector<std::wstring> lines = NotificationBodyLines(notification.body);
        for (const std::wstring& line : lines)
            height += NotificationBodyLineHeight(line, width) + 2.0f;
        return MaxValue(18.0f, height);
    }

    float NotificationBodyTop(const AppNotification& notification, float itemTop, float width) const
    {
        float y = itemTop + 6.0f;
        const float timeH = NotificationTimestampHeight(notification, width);
        if (timeH > 0.0f)
            y += timeH + 3.0f;
        y += NotificationTitleHeight(notification, width) + 3.0f;
        return y;
    }

    int NotificationBodyLineIndexAtY(const AppNotification& notification, float itemTop, float width, float y) const
    {
        if (notification.body.empty())
            return -1;

        float lineTop = NotificationBodyTop(notification, itemTop, width);
        const std::vector<std::wstring> lines = NotificationBodyLines(notification.body);
        for (size_t i = 0; i < lines.size(); ++i) {
            const float lineH = NotificationBodyLineHeight(lines[i], width) + 2.0f;
            if (y >= lineTop && y <= lineTop + lineH)
                return static_cast<int>(i);
            lineTop += lineH;
        }
        return -1;
    }

    float NotificationItemHeight(const AppNotification& notification, float width) const
    {
        width = MaxValue(1.0f, width);
        const float timeH = NotificationTimestampHeight(notification, width);
        const float titleH = NotificationTitleHeight(notification, width);
        const float bodyH = NotificationBodyHeight(notification, width);

        float height = 14.0f + titleH + 14.0f;
        if (timeH > 0.0f)
            height += timeH + 3.0f;
        if (bodyH > 0.0f)
            height += bodyH + 5.0f;
        return height;
    }

    float NotificationHistoryContentHeight(float width) const
    {
        if (m_notificationHistory.empty())
            return 34.0f;

        float height = 0.0f;
        for (const AppNotification& notification : m_notificationHistory)
            height += NotificationItemHeight(notification, width);
        return height;
    }

    static D2D1_RECT_F ScrollbarThumbRect(const D2D1_RECT_F& track, float contentHeight, float viewportHeight, float scrollOffset)
    {
        return MapOverlayUiRenderer::ScrollbarThumbRect(track, contentHeight, viewportHeight, scrollOffset);
    }

    bool SetNotificationHistoryScrollFromThumbY(float y, float dragOffset)
    {
        const NotificationLayout layout = BuildNotificationLayout(BuildViewState());
        if (!layout.hasHistory)
            return false;

        EnsureDeviceResources();
        if (!m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return false;

        const D2D1_RECT_F contentRect = NotificationHistoryContentRect(layout.historyRect);
        const float viewportH = MaxValue(1.0f, contentRect.bottom - contentRect.top);
        const float contentW = MaxValue(1.0f, contentRect.right - contentRect.left);
        const float contentH = NotificationHistoryContentHeight(contentW);
        if (contentH <= viewportH)
            return false;

        const D2D1_RECT_F track = NotificationHistoryScrollTrackRect(layout.historyRect);
        const D2D1_RECT_F thumb = ScrollbarThumbRect(track, contentH, viewportH, m_notificationHistoryScroll);
        const float travel = MaxValue(1.0f, (track.bottom - track.top) - (thumb.bottom - thumb.top));
        const float thumbTop = ClampValue(y - dragOffset, track.top, track.bottom - (thumb.bottom - thumb.top));
        const float maxScroll = MaxValue(0.0f, contentH - viewportH);
        m_notificationHistoryScroll = ClampValue(((thumbTop - track.top) / travel) * maxScroll, 0.0f, maxScroll);
        Invalidate();
        return true;
    }

    float ClampNotificationHistoryScroll(float offset) const
    {
        return MaxValue(0.0f, offset);
    }

    float MaxNotificationHistoryScroll(const D2D1_RECT_F& panelRect) const
    {
        const D2D1_RECT_F contentRect = NotificationHistoryContentRect(panelRect);
        const float viewportH = MaxValue(1.0f, contentRect.bottom - contentRect.top);
        const float contentH = NotificationHistoryContentHeight(MaxValue(1.0f, contentRect.right - contentRect.left));
        return MaxValue(0.0f, contentH - viewportH);
    }

    bool HitNotificationInterface(int x, int y) const
    {
        if (!m_showNotificationHistory && !m_hasActiveNotification)
            return false;

        if (m_notificationContextMenuVisible && PointInRect(x, y, m_notificationContextMenuRect))
            return true;

        const NotificationLayout layout = BuildNotificationLayout(BuildViewState());
        if (m_showNotificationHistory && PointInRect(x, y, layout.historyToggleRect))
            return true;
        if (m_showNotificationHistory && layout.historyProgress <= 0.04f &&
            PointInRect(x, y, layout.historyCollapsedRect))
        {
            return true;
        }
        if (m_showNotificationHistory && layout.historyProgress > 0.04f && PointInRect(x, y, layout.historyRect))
            return true;
        if (m_hasActiveNotification && m_hasLastActiveNotificationRect && PointInRect(x, y, m_lastActiveNotificationRect))
            return true;
        if (m_hasActiveNotification) {
            D2D1_RECT_F fallback = layout.bannerRect;
            fallback.bottom = fallback.top + 160.0f;
            return PointInRect(x, y, fallback);
        }
        return false;
    }

    D2D1_RECT_F BuildOverlayContextMenuRect(int x, int y, float width, float height) const
    {
        RECT rc{};
        GetClientRect(m_hwnd, &rc);
        const float pad = 8.0f;
        float left = static_cast<float>(x);
        float top = static_cast<float>(y);
        const float maxLeft = MaxValue(pad, static_cast<float>(rc.right) - width - pad);
        const float maxTop = MaxValue(pad, static_cast<float>(rc.bottom) - height - pad);
        left = ClampValue(left, pad, maxLeft);
        top = ClampValue(top, pad, maxTop);
        return D2D1::RectF(left, top, left + width, top + height);
    }

    D2D1_RECT_F BuildNotificationContextMenuRect(int x, int y) const
    {
        const std::wstring type = ToLower(Trim(m_notificationContextMenuItem.sourceType));
        const bool excludable =
            type == L"incident" ||
            type == L"earthquake" ||
            type == L"weather_system" ||
            type == L"weather_warning" ||
            type == L"flood";
        return BuildOverlayContextMenuRect(x, y, 176.0f, excludable ? 126.0f : 42.0f);
    }

    static D2D1_RECT_F ContextMenuItemRect(const D2D1_RECT_F& menuRect, int index, int count)
    {
        const float pad = 6.0f;
        const float gap = 5.0f;
        const float itemH = (menuRect.bottom - menuRect.top - pad * 2.0f - gap * MaxValue(0, count - 1)) / MaxValue(1, count);
        const float top = menuRect.top + pad + static_cast<float>(index) * (itemH + gap);
        return D2D1::RectF(menuRect.left + pad, top, menuRect.right - pad, top + itemH);
    }

    bool HandleOverlayContextMenuPointerDown(int x, int y)
    {
        if (m_countdownPresetContextMenuVisible) {
            const bool hitMenu = PointInRect(x, y, m_countdownPresetContextMenuRect);
            const bool hitEdit = hitMenu &&
                PointInRect(x, y, ContextMenuItemRect(m_countdownPresetContextMenuRect, 0, 1));
            const size_t index = m_countdownPresetContextMenuIndex;
            HideOverlayContextMenus();
            if (hitEdit && index < m_countdownPresets.size()) {
                BeginCountdownEdit(static_cast<int>(index));
                return true;
            }
            return hitMenu;
        }

        if (m_mapContextMenu) {
            const auto menu = std::move(*m_mapContextMenu);
            HideOverlayContextMenus();
            if (!PointInRect(x, y, menu.bounds))
                return false;

            // A popup click isn't a click on the map beneath it.
            m_notificationUiMouseDown = true;
            SetCapture(m_hwnd);
            const int count = static_cast<int>(menu.items.size());
            for (int i = 0; i < count; ++i) {
                if (!PointInRect(x, y, ContextMenuItemRect(menu.bounds, i, count)))
                    continue;
                switch (menu.items[i].action) {
                case MapContextAction::AddNote:
                    StartDraftNoteAt(menu.noteAnchor->lat, menu.noteAnchor->lon);
                    break;
                case MapContextAction::MarkAsRead:
                    HandleAllIncidentsRequest(m_allIncidents.MarkUnreadAsRead(menu.unreadTab, menu.unreadKey));
                    break;
                case MapContextAction::ToggleExclusion:
                    if (m_onEventAction)
                        m_onEventAction(menu.sourceType, menu.id, menu.excluded ? L"unexclude" : L"exclude");
                    break;
                }
                break;
            }
            return true;
        }

        if (m_mapDisplayContextMenuVisible) {
            const bool hitMenu = PointInRect(x, y, m_mapDisplayContextMenuRect);
            const bool hitIreland = hitMenu &&
                PointInRect(x, y, ContextMenuItemRect(m_mapDisplayContextMenuRect, 0, 1));
            HideOverlayContextMenus();
            if (hitIreland) {
                const bool visible = !m_showIreland;
                if (m_onIrelandVisibility)
                    m_onIrelandVisibility(visible);
                else
                    SetIrelandVisible(visible);
                return true;
            }
            return hitMenu;
        }

        if (m_chatContextMenuVisible) {
            const bool hitMenu = PointInRect(x, y, m_chatContextMenuRect);
            const size_t index = m_chatContextMenuIndex;
            HideOverlayContextMenus();
            if (hitMenu && index < m_chatMessages.size() && m_onChatMessageAction) {
                m_onChatMessageAction(m_chatMessages[index], L"delete");
                return true;
            }
            return hitMenu;
        }

        if (m_userContextMenuVisible) {
            const bool hitMenu = PointInRect(x, y, m_userContextMenuRect);
            const size_t index = m_userContextMenuIndex;
            std::wstring action;
            if (hitMenu) {
                if (PointInRect(x, y, ContextMenuItemRect(m_userContextMenuRect, 0, 3)))
                    action = L"private";
                else if (PointInRect(x, y, ContextMenuItemRect(m_userContextMenuRect, 1, 3)))
                    action = L"mute";
                else if (PointInRect(x, y, ContextMenuItemRect(m_userContextMenuRect, 2, 3)))
                    action = L"kick";
            }

            const std::vector<UsersPanelEntry> entries = UsersPanelEntries();
            const bool online = !m_onlineUsersStale && index < entries.size() && entries[index].online;
            HideOverlayContextMenus();
            if (!action.empty() && index < entries.size() && m_onUserAction &&
                (action == L"private" || online)) {
                m_onUserAction(entries[index].user, action);
                return true;
            }
            return hitMenu;
        }

        if (m_notificationContextMenuVisible)
            return HandleNotificationContextMenuPointerDown(x, y);

        return false;
    }

    bool HandleNotificationContextMenuPointerDown(int x, int y)
    {
        if (!m_notificationContextMenuVisible)
            return false;

        const bool hitMenu = PointInRect(x, y, m_notificationContextMenuRect);
        const size_t index = m_notificationContextMenuIndex;
        std::wstring action;
        const std::wstring type = ToLower(Trim(m_notificationContextMenuItem.sourceType));
        const bool excludable =
            type == L"incident" ||
            type == L"earthquake" ||
            type == L"weather_system" ||
            type == L"weather_warning" ||
            type == L"flood";
        if (hitMenu && index < m_notificationHistory.size()) {
            if (PointInRect(x, y, ContextMenuItemRect(m_notificationContextMenuRect, 0, excludable ? 3 : 1)))
                action = L"delete";
            else if (excludable && !m_notificationContextMenuItem.excluded &&
                PointInRect(x, y, ContextMenuItemRect(m_notificationContextMenuRect, 1, 3)))
                action = L"exclude";
            else if (excludable && m_notificationContextMenuItem.excluded &&
                PointInRect(x, y, ContextMenuItemRect(m_notificationContextMenuRect, 2, 3)))
                action = L"unexclude";
        }
        m_notificationContextMenuVisible = false;
        m_notificationContextMenuIndex = static_cast<size_t>(-1);

        if (action == L"delete" && m_onNotificationHistoryDelete && index < m_notificationHistory.size()) {
            m_onNotificationHistoryDelete(index);
            Invalidate();
            return true;
        }
        if (!action.empty() && action != L"delete" && m_onNotificationHistoryAction &&
            index < m_notificationHistory.size())
        {
            m_onNotificationHistoryAction(m_notificationContextMenuItem, action);
            Invalidate();
            return true;
        }

        Invalidate();
        return hitMenu;
    }

    bool HandleNotificationPointerDown(int x, int y)
    {
        if (HandleNotificationContextMenuPointerDown(x, y))
            return true;

        if (!m_showNotificationHistory)
            return false;

        const NotificationLayout layout = BuildNotificationLayout(BuildViewState());
        if (!layout.hasHistory)
            return false;

        if (PointInRect(x, y, layout.historyToggleRect)) {
            ClearOverlayInputFocus();
            m_notificationHistoryCollapsed = !m_notificationHistoryCollapsed;
            ClampNotificationHistoryPanelOffsets(BuildViewState());
            StartNotificationHistoryAnimation(m_notificationHistoryCollapsed ? 0.0f : 1.0f);
            NotifyOverlayPositionsChanged();
            Invalidate();
            return true;
        }

        if (layout.historyProgress <= 0.04f &&
            PointInRect(x, y, layout.historyCollapsedDragRect))
        {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingNotificationHistoryPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        if (layout.historyProgress <= 0.04f || !PointInRect(x, y, layout.historyRect))
            return false;

        if (PointInRect(x, y, NotificationHistoryCloseRect(layout.historyRect))) {
            ClearOverlayInputFocus();
            if (m_onPanelClose)
                m_onPanelClose(L"notification_history");
            Invalidate();
            return true;
        }

        if (PointInRect(x, y, NotificationHistoryClearRect(layout.historyRect))) {
            ClearOverlayInputFocus();
            m_notificationHistoryScroll = 0.0f;
            if (m_onNotificationHistoryClear)
                m_onNotificationHistoryClear();
            Invalidate();
            return true;
        }

        if (PointInRect(x, y, layout.historyDragRect)) {
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            m_draggingNotificationHistoryPanel = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            return true;
        }

        const D2D1_RECT_F contentRect = NotificationHistoryContentRect(layout.historyRect);
        const float viewportH = MaxValue(1.0f, contentRect.bottom - contentRect.top);
        const float contentW = MaxValue(1.0f, contentRect.right - contentRect.left);
        const float contentH = NotificationHistoryContentHeight(contentW);
        const D2D1_RECT_F track = NotificationHistoryScrollTrackRect(layout.historyRect);
        if (contentH > viewportH && PointInRect(x, y, track)) {
            const D2D1_RECT_F thumb = ScrollbarThumbRect(track, contentH, viewportH, m_notificationHistoryScroll);
            m_draggingNotificationHistoryScrollbar = true;
            m_notificationHistoryScrollbarDragOffset = PointInRect(x, y, thumb)
                ? static_cast<float>(y) - thumb.top
                : (thumb.bottom - thumb.top) * 0.5f;
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            SetNotificationHistoryScrollFromThumbY(static_cast<float>(y), m_notificationHistoryScrollbarDragOffset);
            return true;
        }

        if (contentH > viewportH && PointInRect(x, y, contentRect)) {
            m_draggingNotificationHistoryContent = true;
            m_notificationUiMouseDown = true;
            m_lastMouse = POINT{ x, y };
            ClearOverlayInputFocus();
            SetCapture(m_hwnd);
            return true;
        }

        ClearOverlayInputFocus();
        return false;
    }

    bool NotificationHistoryNotificationAtPoint(int x, int y, AppNotification& notificationOut, size_t* indexOut = nullptr) const
    {
        if (!m_showNotificationHistory)
            return false;

        const NotificationLayout layout = BuildNotificationLayout(BuildViewState());
        if (!layout.hasHistory || layout.historyProgress <= 0.04f || !PointInRect(x, y, layout.historyRect))
            return false;
        if (PointInRect(x, y, layout.historyToggleRect) ||
            PointInRect(x, y, NotificationHistoryClearRect(layout.historyRect)) ||
            PointInRect(x, y, NotificationHistoryCloseRect(layout.historyRect)))
            return false;

        const D2D1_RECT_F contentRect = NotificationHistoryContentRect(layout.historyRect);
        if (!PointInRect(x, y, contentRect))
            return false;

        const float contentW = MaxValue(1.0f, contentRect.right - contentRect.left);
        float itemTop = contentRect.top - m_notificationHistoryScroll;
        for (size_t i = 0; i < m_notificationHistory.size(); ++i) {
            const AppNotification& notification = m_notificationHistory[i];
            const float itemH = NotificationItemHeight(notification, contentW);
            if (static_cast<float>(y) >= itemTop && static_cast<float>(y) <= itemTop + itemH) {
                notificationOut = notification;
                if (indexOut)
                    *indexOut = i;
                const int lineIndex = NotificationBodyLineIndexAtY(notification, itemTop, contentW, static_cast<float>(y));
                if (lineIndex >= 0 && static_cast<size_t>(lineIndex) < notification.links.size()) {
                    const AppNotificationLink& link = notification.links[static_cast<size_t>(lineIndex)];
                    if (!link.sourceType.empty() && !link.sourceId.empty()) {
                        notificationOut.sourceType = link.sourceType;
                        notificationOut.sourceId = link.sourceId;
                        notificationOut.body = link.text;
                        notificationOut.excluded = link.excluded;
                        notificationOut.links.clear();
                    }
                }
                else if (!notification.links.empty() &&
                    notification.sourceType.empty() &&
                    notification.sourceId.empty() &&
                    !notification.links.front().sourceType.empty() &&
                    !notification.links.front().sourceId.empty())
                {
                    notificationOut.sourceType = notification.links.front().sourceType;
                    notificationOut.sourceId = notification.links.front().sourceId;
                    notificationOut.body = notification.links.front().text;
                    notificationOut.links.clear();
                }
                return true;
            }
            itemTop += itemH;
        }
        return false;
    }

    bool HandleNotificationHistoryRightClick(int x, int y)
    {
        if (!m_onNotificationHistoryDelete)
            return false;

        AppNotification notification;
        size_t index = static_cast<size_t>(-1);
        if (!NotificationHistoryNotificationAtPoint(x, y, notification, &index))
            return false;
        if (index == static_cast<size_t>(-1))
            return false;

        m_notificationContextMenuVisible = true;
        m_notificationContextMenuIndex = index;
        m_notificationContextMenuItem = std::move(notification);
        m_notificationContextMenuRect = BuildNotificationContextMenuRect(x, y);
        ClearOverlayInputFocus();
        Invalidate();
        return true;
    }

    bool TryActivateNotificationHistoryItem(int x, int y)
    {
        AppNotification notification;
        if (!NotificationHistoryNotificationAtPoint(x, y, notification))
            return false;

        if (m_onNotificationHistoryActivate)
            m_onNotificationHistoryActivate(notification);
        return true;
    }

    bool TryScrollNotificationHistoryAt(int x, int y, short delta)
    {
        if (!m_showNotificationHistory)
            return false;

        const NotificationLayout layout = BuildNotificationLayout(BuildViewState());
        if (layout.historyProgress <= 0.04f || !PointInRect(x, y, layout.historyRect))
            return false;

        EnsureDeviceResources();
        if (!m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return true;

        const float maxScroll = MaxNotificationHistoryScroll(layout.historyRect);
        const float direction = delta > 0 ? -1.0f : 1.0f;
        m_notificationHistoryScroll = ClampValue(
            m_notificationHistoryScroll + direction * kNotificationScrollStep,
            0.0f,
            maxScroll);
        Invalidate();
        return true;
    }

    void DrawActiveNotification(const NotificationLayout& layout, const ViewState& view)
    {
        m_hasLastActiveNotificationRect = false;
        if (!m_hasActiveNotification || !m_rt)
            return;

        D2D1_RECT_F rect = layout.bannerRect;
        const float contentW = MaxValue(1.0f, rect.right - rect.left - kOverlayUiPadding * 2.0f);
        const std::wstring title = m_activeNotification.title.empty() ? L"Notification" : m_activeNotification.title;
        const float titleH = MaxValue(20.0f, m_overlayUi.MeasureTextHeight(title, m_overlayUi.TitleFormat(), contentW));
        const float bodyH = m_activeNotification.body.empty()
            ? 0.0f
            : MaxValue(18.0f, m_overlayUi.MeasureTextHeight(m_activeNotification.body, m_overlayUi.BodyFormat(), contentW));
        const float timestampH = m_activeNotification.timestamp.empty()
            ? 0.0f
            : MaxValue(13.0f, m_overlayUi.MeasureTextHeight(m_activeNotification.timestamp, m_overlayUi.SmallFormat(), contentW));
        const float desiredH = kOverlayUiPadding * 2.0f + titleH + timestampH + (bodyH > 0.0f ? bodyH + 6.0f : 0.0f);
        rect.bottom = rect.top + ClampValue(desiredH, 58.0f, MaxValue(82.0f, static_cast<float>(view.height) * 0.38f));
        const float progress = ClampValue(m_activeNotificationProgress, 0.0f, 1.0f);
        if (progress <= 0.02f)
            return;

        const float offsetY = -(rect.bottom - rect.top + 12.0f) * (1.0f - progress);
        rect.top += offsetY;
        rect.bottom += offsetY;
        m_lastActiveNotificationRect = rect;
        m_hasLastActiveNotificationRect = true;

        m_overlayUi.DrawGlassPanel(rect, 12.0f);
        m_rt->FillRectangle(D2D1::RectF(rect.left, rect.top + 10.0f, rect.left + 3.0f, rect.bottom - 10.0f), m_overlayUi.AccentBrush());

        float y = rect.top + kOverlayUiPadding - 1.0f;
        D2D1_RECT_F titleRect = D2D1::RectF(rect.left + kOverlayUiPadding, y, rect.right - kOverlayUiPadding, y + titleH + 3.0f);
        m_overlayUi.DrawLabel(title, m_overlayUi.TitleFormat(), titleRect);
        y += titleH + 3.0f;

        if (!m_activeNotification.timestamp.empty()) {
            D2D1_RECT_F timeRect = D2D1::RectF(rect.left + kOverlayUiPadding, y, rect.right - kOverlayUiPadding, y + timestampH + 2.0f);
            m_overlayUi.DrawLabel(m_activeNotification.timestamp, m_overlayUi.SmallFormat(), timeRect, m_overlayUi.MutedTextBrush());
            y += timestampH + 2.0f;
        }

        if (!m_activeNotification.body.empty()) {
            D2D1_RECT_F bodyRect = D2D1::RectF(rect.left + kOverlayUiPadding, y + 3.0f, rect.right - kOverlayUiPadding, rect.bottom - kOverlayUiPadding + 4.0f);
            m_overlayUi.DrawLabel(m_activeNotification.body, m_overlayUi.BodyFormat(), bodyRect);
        }
    }

    void DrawNotificationHistory(const NotificationLayout& layout)
    {
        m_hasLastNotificationHistoryRect = false;
        if (!m_showNotificationHistory || !layout.hasHistory || !m_rt)
            return;

        const D2D1_RECT_F rect = layout.historyRect;
        const OverlayButton toggleButton = MakeOverlayButton(m_notificationHistoryCollapsed ? L"<" : L">", layout.historyToggleRect);
        if (layout.historyProgress <= 0.04f) {
            m_overlayUi.DrawGlassPanel(layout.historyCollapsedRect, 10.0f);
            m_overlayUi.DrawLabel(L"Notification History", m_overlayUi.TitleFormat(),
                D2D1::RectF(
                    layout.historyToggleRect.right + 8.0f,
                    layout.historyCollapsedRect.top + 11.0f,
                    layout.historyCollapsedRect.right - 10.0f,
                    layout.historyCollapsedRect.bottom - 7.0f));
            m_overlayUi.DrawButton(toggleButton);
            return;
        }

        if (rect.right - rect.left < 120.0f || rect.bottom - rect.top < 120.0f)
            return;

        m_lastNotificationHistoryRect = rect;
        m_hasLastNotificationHistoryRect = true;
        m_overlayUi.DrawGlassPanel(rect, 12.0f);
        m_overlayUi.DrawButton(toggleButton);

        D2D1_RECT_F titleRect = D2D1::RectF(
            layout.historyToggleRect.right + kOverlayTogglePadding,
            rect.top + kOverlayUiPadding - 1.0f,
            NotificationHistoryClearRect(rect).left - 8.0f,
            rect.top + kOverlayUiPadding + 22.0f);
        m_overlayUi.DrawLabel(L"Notification History", m_overlayUi.TitleFormat(), titleRect);
        m_overlayUi.DrawButton(MakeOverlayButton(L"Clear", NotificationHistoryClearRect(rect), !m_notificationHistory.empty()));
        m_overlayUi.DrawButton(MakeOverlayButton(L"X", NotificationHistoryCloseRect(rect)));

        std::wstring countText = m_notificationHistory.empty()
            ? L"No notifications yet"
            : std::to_wstring(m_notificationHistory.size()) + L" recent notification(s)";
        D2D1_RECT_F countRect = D2D1::RectF(
            layout.historyToggleRect.right + kOverlayTogglePadding,
            rect.top + kOverlayUiPadding + 23.0f,
            rect.right - kOverlayUiPadding,
            rect.top + kOverlayUiPadding + 43.0f);
        m_overlayUi.DrawLabel(countText, m_overlayUi.SmallFormat(), countRect, m_overlayUi.MutedTextBrush());
        m_overlayUi.DrawSeparator(rect.left + kOverlayUiPadding, rect.right - kOverlayUiPadding, rect.top + 52.0f);

        const D2D1_RECT_F contentRect = NotificationHistoryContentRect(rect);
        const float viewportH = MaxValue(1.0f, contentRect.bottom - contentRect.top);
        const float contentW = MaxValue(1.0f, contentRect.right - contentRect.left);
        const float contentH = NotificationHistoryContentHeight(contentW);
        const float maxScroll = MaxValue(0.0f, contentH - viewportH);
        m_notificationHistoryScroll = ClampValue(m_notificationHistoryScroll, 0.0f, maxScroll);

        m_rt->PushAxisAlignedClip(contentRect, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        if (m_notificationHistory.empty()) {
            D2D1_RECT_F emptyRect = D2D1::RectF(contentRect.left, contentRect.top + 6.0f, contentRect.right, contentRect.top + 44.0f);
            m_overlayUi.DrawLabel(L"No notifications yet.", m_overlayUi.BodyFormat(), emptyRect, m_overlayUi.MutedTextBrush());
        }
        else {
            float y = contentRect.top - m_notificationHistoryScroll;
            for (const AppNotification& notification : m_notificationHistory) {
                const float itemH = NotificationItemHeight(notification, contentW);
                if (y + itemH >= contentRect.top && y <= contentRect.bottom) {
                    float itemY = y + 6.0f;
                    if (!notification.timestamp.empty()) {
                        const float timeH = NotificationTimestampHeight(notification, contentW);
                        D2D1_RECT_F timeRect = D2D1::RectF(contentRect.left, itemY, contentRect.right, itemY + timeH + 1.0f);
                        m_overlayUi.DrawLabel(notification.timestamp, m_overlayUi.SmallFormat(), timeRect, m_overlayUi.MutedTextBrush());
                        itemY += timeH + 3.0f;
                    }

                    const float titleH = NotificationTitleHeight(notification, contentW);
                    D2D1_RECT_F itemTitleRect = D2D1::RectF(contentRect.left, itemY, contentRect.right, itemY + titleH + 2.0f);
                    ID2D1Brush* itemBrush = notification.excluded ? m_exclusionBrush.Get() : m_overlayUi.TextBrush();
                    m_overlayUi.DrawLabel(notification.title, m_overlayUi.TitleFormat(), itemTitleRect, itemBrush);
                    itemY += titleH + 3.0f;

                    if (!notification.body.empty()) {
                        const std::vector<std::wstring> lines = NotificationBodyLines(notification.body);
                        for (size_t lineIndex = 0; lineIndex < lines.size(); ++lineIndex) {
                            const std::wstring& line = lines[lineIndex];
                            const float lineH = NotificationBodyLineHeight(line, contentW);
                            D2D1_RECT_F bodyRect = D2D1::RectF(contentRect.left, itemY, contentRect.right, itemY + lineH + 2.0f);
                            const bool excludedLine =
                                lineIndex < notification.links.size() &&
                                notification.links[lineIndex].excluded;
                            m_overlayUi.DrawLabel(
                                line,
                                excludedLine && m_noteTextFormat ? m_noteTextFormat.Get() : m_overlayUi.BodyFormat(),
                                bodyRect,
                                excludedLine ? m_exclusionBrush.Get() : m_overlayUi.TextBrush());
                            itemY += lineH + 2.0f;
                        }
                    }

                    m_overlayUi.DrawSeparator(contentRect.left, contentRect.right, y + itemH - 5.0f);
                }
                y += itemH;
            }
        }
        m_rt->PopAxisAlignedClip();

        D2D1_RECT_F scrollTrack = NotificationHistoryScrollTrackRect(rect);
        m_overlayUi.DrawScrollbar(scrollTrack, contentH, viewportH, m_notificationHistoryScroll);
    }

    void DrawNotificationContextMenu()
    {
        if (!m_notificationContextMenuVisible || !m_rt)
            return;

        m_overlayUi.DrawGlassPanel(m_notificationContextMenuRect, 8.0f);
        const bool hasItem = m_notificationContextMenuIndex < m_notificationHistory.size();
        const std::wstring type = ToLower(Trim(m_notificationContextMenuItem.sourceType));
        const bool excludable = hasItem &&
            (type == L"incident" ||
                type == L"earthquake" ||
                type == L"weather_system" ||
                type == L"weather_warning" ||
                type == L"flood");
        const int count = excludable ? 3 : 1;
        m_overlayUi.DrawButton(MakeOverlayButton(L"Delete", ContextMenuItemRect(m_notificationContextMenuRect, 0, count), hasItem));
        if (excludable) {
            m_overlayUi.DrawButton(MakeOverlayButton(
                L"Add to exclusion",
                ContextMenuItemRect(m_notificationContextMenuRect, 1, count),
                hasItem && !m_notificationContextMenuItem.excluded));
            m_overlayUi.DrawButton(MakeOverlayButton(
                L"Remove from exclusion",
                ContextMenuItemRect(m_notificationContextMenuRect, 2, count),
                hasItem && m_notificationContextMenuItem.excluded));
        }
    }

    void DrawChatContextMenu()
    {
        if (!m_chatContextMenuVisible || !m_rt)
            return;

        m_overlayUi.DrawGlassPanel(m_chatContextMenuRect, 8.0f);
        OverlayButton deleteButton = MakeOverlayButton(
            L"Delete",
            ContextMenuItemRect(m_chatContextMenuRect, 0, 1),
            m_chatContextMenuIndex < m_chatMessages.size() && !m_chatMessages[m_chatContextMenuIndex].id.empty());
        m_overlayUi.DrawButton(deleteButton);
    }

    void DrawUserContextMenu()
    {
        if (!m_userContextMenuVisible || !m_rt)
            return;

        m_overlayUi.DrawGlassPanel(m_userContextMenuRect, 8.0f);
        const std::vector<UsersPanelEntry> entries = UsersPanelEntries();
        const bool hasUser = m_userContextMenuIndex < entries.size();
        const bool online = !m_onlineUsersStale && hasUser && entries[m_userContextMenuIndex].online;
        m_overlayUi.DrawButton(MakeOverlayButton(L"Private message", ContextMenuItemRect(m_userContextMenuRect, 0, 3), hasUser));
        m_overlayUi.DrawButton(MakeOverlayButton(L"Mute 15m", ContextMenuItemRect(m_userContextMenuRect, 1, 3), online));
        m_overlayUi.DrawButton(MakeOverlayButton(L"Kick", ContextMenuItemRect(m_userContextMenuRect, 2, 3), online));
    }

    void DrawCountdownPresetContextMenu()
    {
        if (!m_countdownPresetContextMenuVisible || !m_rt)
            return;

        m_overlayUi.DrawGlassPanel(m_countdownPresetContextMenuRect, 8.0f);
        m_overlayUi.DrawButton(MakeOverlayButton(
            L"Edit preset",
            ContextMenuItemRect(m_countdownPresetContextMenuRect, 0, 1),
            m_countdownPresetContextMenuIndex < m_countdownPresets.size()));
    }

    void DrawMapDisplayContextMenu()
    {
        if (!m_mapDisplayContextMenuVisible || !m_rt)
            return;

        m_overlayUi.DrawGlassPanel(m_mapDisplayContextMenuRect, 8.0f);
        OverlayToggle ireland;
        ireland.text = L"Ireland";
        ireland.bounds = ContextMenuItemRect(m_mapDisplayContextMenuRect, 0, 1);
        ireland.checked = m_showIreland;
        ireland.hot = PointInRect(m_hoverPoint.x, m_hoverPoint.y, ireland.bounds);
        m_overlayUi.DrawRadio(ireland);
    }

    void DrawMapContextMenu()
    {
        if (!m_mapContextMenu || !m_rt)
            return;

        const auto& menu = *m_mapContextMenu;
        const int count = static_cast<int>(menu.items.size());
        m_overlayUi.DrawGlassPanel(menu.bounds, 8.0f);
        for (int i = 0; i < count; ++i) {
            m_overlayUi.DrawButton(MakeOverlayButton(
                menu.items[i].label, ContextMenuItemRect(menu.bounds, i, count)));
        }
    }

    void DrawOverlayContextMenus()
    {
        if (!m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        DrawNotificationContextMenu();
        DrawChatContextMenu();
        DrawUserContextMenu();
        DrawCountdownPresetContextMenu();
        DrawMapDisplayContextMenu();
        DrawMapContextMenu();
    }

    void DrawNotificationInterface(const ViewState& view)
    {
        m_hasLastActiveNotificationRect = false;
        m_hasLastNotificationHistoryRect = false;
        if ((!m_hasActiveNotification && !m_showNotificationHistory) || !m_rt)
            return;
        if (!m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        const NotificationLayout layout = BuildNotificationLayout(view);
        DrawNotificationHistory(layout);
        DrawActiveNotification(layout, view);
    }

    void DrawAlertOverlay(const ViewState& view)
    {
        const TrafficAlert* alert = FindAlertById(m_hoveredAlertId);
        if (!alert || !alert->hasLocation)
            return;

        const D2D1_POINT_2F location =
            GeoToScreen(view, alert->latitude, alert->longitude);
        const D2D1_POINT_2F marker = AlertMarkerHeadCenter(
            location,
            alert->id == m_selectedId);
        const bool hasLaneOverlay = HasLaneClosureOverlay(*alert);
        int total = 0;
        int closed = 0;
        if (hasLaneOverlay) {
            total = alert->lanesTotal > 0 ? alert->lanesTotal : static_cast<int>(alert->laneImageUrls.size());
            if (total == 0)
                total = static_cast<int>(alert->laneClosedStates.size());
            total = ClampValue(total, 1, 8);
            closed = ClampValue(alert->lanesClosed, 0, total);
            if (closed == 0 && alert->lanesTotal == 0 && !alert->laneImageUrls.empty())
                closed = total;
        }

        const float icon = 34.0f;
        const float gap = 4.0f;
        const float panelPad = 8.0f;
        const float iconsW = hasLaneOverlay ? (total * icon + (total - 1) * gap) : 0.0f;

        std::wstring roadTitle = alert->road.empty() ? alert->region : alert->road;
        if (roadTitle.empty())
            roadTitle = L"Traffic alert";
        std::wstring alertTitle = alert->title.empty() ? BuildSeverityDisplay(alert->severity) : alert->title;
        std::wstring laneTitle;
        if (hasLaneOverlay)
            laneTitle = L"Lanes closed: " + std::to_wstring(closed) + L" of " + std::to_wstring(total);

        const float maxPanelW = MinValue(420.0f, MaxValue(238.0f, static_cast<float>(view.width) - 16.0f));
        float naturalW = MaxValue(
            MeasureMapTextWidth(roadTitle, m_noteTextFormat.Get(), 4000.0f),
            MeasureMapTextWidth(alertTitle, m_noteTextFormat.Get(), 4000.0f));
        if (hasLaneOverlay)
            naturalW = MaxValue(naturalW, MeasureMapTextWidth(laneTitle, m_noteTextFormat.Get(), 4000.0f));
        float panelW = ClampValue(naturalW + panelPad * 2.0f, 238.0f, maxPanelW);
        if (hasLaneOverlay)
            panelW = MaxValue(panelW, MinValue(maxPanelW, iconsW + panelPad * 2.0f));

        const float contentW = MaxValue(1.0f, panelW - panelPad * 2.0f);
        const float roadH = MaxValue(18.0f, MeasureMapTextHeight(roadTitle, m_noteTextFormat.Get(), contentW));
        const float titleH = MaxValue(18.0f, MeasureMapTextHeight(alertTitle, m_noteTextFormat.Get(), contentW));
        const float laneH = hasLaneOverlay ? MaxValue(18.0f, MeasureMapTextHeight(laneTitle, m_noteTextFormat.Get(), contentW)) : 0.0f;
        const float textH = roadH + 2.0f + titleH + (hasLaneOverlay ? laneH + 2.0f : 0.0f);
        const float panelH = panelPad * 2.0f + textH + (hasLaneOverlay ? icon + 8.0f : 0.0f);

        float left = marker.x + 18.0f;
        float top = marker.y - panelH - 18.0f;
        if (left + panelW > view.width - 8.0f)
            left = marker.x - panelW - 18.0f;
        if (left < 8.0f)
            left = 8.0f;
        if (top < 8.0f)
            top = marker.y + 22.0f;
        if (top + panelH > view.height - 8.0f)
            top = view.height - panelH - 8.0f;

        D2D1_ROUNDED_RECT panel = D2D1::RoundedRect(D2D1::RectF(left, top, left + panelW, top + panelH), 8.0f, 8.0f);
        m_rt->FillRoundedRectangle(panel, m_panelBrush.Get());
        m_rt->DrawRoundedRectangle(panel, m_borderBrush.Get(), 1.0f);

        if (m_noteTextFormat) {
            float y = top + panelPad - 1.0f;
            D2D1_RECT_F roadRect = D2D1::RectF(left + panelPad, y, left + panelW - panelPad, y + roadH + 2.0f);
            m_rt->DrawTextW(roadTitle.c_str(), static_cast<UINT32>(roadTitle.size()), m_noteTextFormat.Get(), roadRect, m_textBrush.Get(), D2D1_DRAW_TEXT_OPTIONS_CLIP);
            y += roadH + 2.0f;

            D2D1_RECT_F titleRect = D2D1::RectF(left + panelPad, y, left + panelW - panelPad, y + titleH + 2.0f);
            m_rt->DrawTextW(alertTitle.c_str(), static_cast<UINT32>(alertTitle.size()), m_noteTextFormat.Get(), titleRect, m_textBrush.Get(), D2D1_DRAW_TEXT_OPTIONS_CLIP);
            y += titleH + 2.0f;

            if (hasLaneOverlay) {
                D2D1_RECT_F laneRect = D2D1::RectF(left + panelPad, y, left + panelW - panelPad, y + laneH + 2.0f);
                m_rt->DrawTextW(laneTitle.c_str(), static_cast<UINT32>(laneTitle.size()), m_noteTextFormat.Get(), laneRect, m_textBrush.Get(), D2D1_DRAW_TEXT_OPTIONS_CLIP);
            }
        }

        if (!hasLaneOverlay)
            return;

        float x = left + panelPad;
        const float y = top + panelPad + textH + 6.0f;
        for (int i = 0; i < total; ++i) {
            bool drewBitmap = false;
            if (i < static_cast<int>(alert->laneImageUrls.size())) {
                ComPtr<ID2D1Bitmap> bmp = LoadCachedLaneBitmap(alert->laneImageUrls[i]);
                if (bmp) {
                    m_rt->DrawBitmap(bmp.Get(), D2D1::RectF(x, y, x + icon, y + icon));
                    drewBitmap = true;
                }
            }
            if (!drewBitmap) {
                bool laneClosed = i < closed;
                if (i < static_cast<int>(alert->laneClosedStates.size()))
                    laneClosed = alert->laneClosedStates[static_cast<size_t>(i)];
                DrawFallbackLaneIcon(x, y, icon, laneClosed);
            }
            x += icon + gap;
        }
    }

    void DrawMarkers(const ViewState& view)
    {
        const int width = view.width;
        const int height = view.height;

        for (size_t i = 0; i < m_alerts.size(); ++i) {
            const bool selected = (m_alerts[i].id == m_selectedId);

            if (!m_alerts[i].hasLocation ||
                !IsGeoPointInView(view, m_alerts[i].latitude, m_alerts[i].longitude))
            {
                continue;
            }

            const D2D1_POINT_2F location =
                GeoToScreen(view, m_alerts[i].latitude, m_alerts[i].longitude);
            if (location.x < -40.0f || location.y < -40.0f ||
                location.x > width + 40.0f || location.y > height + 40.0f)
            {
                continue;
            }

            ID2D1SolidColorBrush* sevBrush = BrushForSeverity(m_alerts[i].severity);

            float outerR = AlertMarkerOuterRadius(selected);
            float innerR = selected ? 8.0f : 6.0f;

            const D2D1_POINT_2F p =
                AlertMarkerHeadCenter(location, selected);
            const D2D1_POINT_2F tip = location;
            ID2D1PathGeometry* pinGeometry = selected
                ? m_selectedAlertPinGeometry.Get()
                : m_alertPinGeometry.Get();
            if (pinGeometry) {
                D2D1_MATRIX_3X2_F previousTransform{};
                m_rt->GetTransform(&previousTransform);
                m_rt->SetTransform(
                    D2D1::Matrix3x2F::Translation(tip.x, tip.y) * previousTransform);
                if (m_alerts[i].excluded)
                    m_rt->DrawGeometry(pinGeometry, m_exclusionBrush.Get(), 4.0f);
                m_rt->FillGeometry(pinGeometry, sevBrush);
                m_rt->SetTransform(previousTransform);
            }

            D2D1_ELLIPSE outer = D2D1::Ellipse(p, outerR, outerR);
            D2D1_ELLIPSE inner = D2D1::Ellipse(p, innerR, innerR);

            if (m_alerts[i].excluded)
                m_rt->DrawEllipse(
                    D2D1::Ellipse(p, outerR + 3.0f, outerR + 3.0f),
                    m_exclusionBrush.Get(),
                    3.5f);
            if (selected) {
                const float selectedRadius = outerR + (m_alerts[i].excluded ? 9.0f : 5.0f);
                m_rt->DrawEllipse(
                    D2D1::Ellipse(p, selectedRadius, selectedRadius),
                    m_selectedBrush.Get(),
                    4.0f);
                m_rt->DrawEllipse(
                    D2D1::Ellipse(p, selectedRadius + 4.0f, selectedRadius + 4.0f),
                    m_selectedBrush.Get(),
                    1.25f);
            }

            m_rt->FillEllipse(outer, sevBrush);
            m_rt->FillEllipse(inner, m_textBrush.Get());
            m_rt->DrawEllipse(outer, m_borderBrush.Get(), selected ? 2.5f : 1.5f);

            if (m_showIncidentOverlayLabels) {
                std::wstring label = BuildAlertSummary(m_alerts[i]);
                if (!label.empty())
                    DrawMeasuredBlipLabel(view, p, outerR, label, sevBrush, 150.0f, 380.0f);
            }
        }
    }

    ComPtr<ID2D1Bitmap> PrepareTileBitmap(const TileKey& key, bool interactive, ULONGLONG useTime)
    {
        auto entry = interactive ? FindTile(key) : GetOrCreateTile(key);
        if (!entry)
            return {};

        std::vector<BYTE> bytes;
        {
            std::lock_guard<std::mutex> lk(entry->mutex);
            entry->lastUsedMs = useTime;
            if (entry->bitmap)
                return entry->bitmap;
            if (interactive || !entry->ready || entry->failed || entry->bytes.empty())
                return {};
            if (m_tileBitmapDecodesThisFrame >= kMaxTileBitmapDecodesPerFrame) {
                m_pendingTileBitmapDecode = true;
                return {};
            }
            bytes = entry->bytes;
            ++m_tileBitmapDecodesThisFrame;
        }

        auto bitmap = CreateBitmapFromBytes(bytes, key.radarTime != 0);
        std::lock_guard<std::mutex> lk(entry->mutex);
        if (bitmap) {
            entry->bitmap = bitmap;
        }
        else {
            entry->bytes.clear();
            entry->ready = false;
            entry->failed = true;
            entry->lastAttemptMs = GetTickCount64();
        }
        return bitmap;
    }

    void DrawTilesForView(const ViewState& tileView, bool interactive, const D2D1_RECT_F* clip = nullptr, bool requestMissingTiles = true)
    {
        int width = std::max(1, tileView.width);
        int height = std::max(1, tileView.height);

        const D2D1_RECT_F viewport = D2D1::RectF(0.0f, 0.0f, static_cast<float>(width), static_cast<float>(height));
        if (clip && !RectsIntersect(*clip, viewport))
            return;

        const float drawLeft = clip ? ClampValue(clip->left, 0.0f, viewport.right) : viewport.left;
        const float drawTop = clip ? ClampValue(clip->top, 0.0f, viewport.bottom) : viewport.top;
        const float drawRight = clip ? ClampValue(clip->right, 0.0f, viewport.right) : viewport.right;
        const float drawBottom = clip ? ClampValue(clip->bottom, 0.0f, viewport.bottom) : viewport.bottom;
        if (drawRight <= drawLeft || drawBottom <= drawTop)
            return;

        double originX = tileView.centerWorld.x - width * 0.5;
        double originY = tileView.centerWorld.y - height * 0.5;

        int startTileX = static_cast<int>(std::floor((originX + drawLeft) / 256.0)) - 1;
        int endTileX = static_cast<int>(std::floor((originX + drawRight) / 256.0)) + 1;
        int startTileY = static_cast<int>(std::floor((originY + drawTop) / 256.0)) - 1;
        int endTileY = static_cast<int>(std::floor((originY + drawBottom) / 256.0)) + 1;

        int tilesPerAxis = 1 << m_zoom;
        const ULONGLONG tileUseTime = GetTickCount64();

        for (int ty = startTileY; ty <= endTileY; ++ty) {
            if (ty < 0 || ty >= tilesPerAxis)
                continue;

            for (int tx = startTileX; tx <= endTileX; ++tx) {
                D2D1_RECT_F dest = D2D1::RectF(
                    static_cast<float>(tx * 256.0 - originX),
                    static_cast<float>(ty * 256.0 - originY),
                    static_cast<float>(tx * 256.0 - originX + 256.0),
                    static_cast<float>(ty * 256.0 - originY + 256.0));
                if (clip && !RectsIntersect(dest, *clip))
                    continue;

                TileKey key{ m_zoom, PositiveModulo(tx, tilesPerAxis), ty };
                const auto bmp = PrepareTileBitmap(key, interactive, tileUseTime);

                if (bmp) {
                    m_rt->DrawBitmap(bmp.Get(), dest, 1.0f, D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR);
                }
                else {
                    const bool drewFallback = TryDrawFallbackTile(key, dest);
                    if (!requestMissingTiles) {
                        // Offscreen scene-cache renders should never fan out into a
                        // large background tile request burst. Visible paints drive
                        // tile loading; cache renders reuse whatever is already ready.
                    }
                    else if (!interactive) {
                        RequestTile(key);
                    }
                    else if (m_interactiveTileRequestsThisFrame < kMaxInteractiveTileRequestsPerFrame) {
                        RequestTile(key);
                        ++m_interactiveTileRequestsThisFrame;
                    }

                    if (!drewFallback)
                        m_rt->FillRectangle(dest, m_placeholderBrush.Get());

                    // Keep the unloaded-tile grid stable during interaction too;
                    // otherwise placeholder/fallback tile boundaries visibly blink
                    // off while panning or zooming.
                    m_rt->DrawRectangle(dest, m_mapGridBrush.Get(), 0.5f);
                }
            }
        }

        if (!interactive)
            PruneTileCache();
    }

    void DrawTiles(bool interactive, const D2D1_RECT_F* clip = nullptr)
    {
        DrawTilesForView(BuildViewState(), interactive, clip);
    }

    template<typename Visit>
    void VisitVisibleRadarTiles(const ViewState& view, int64_t time, Visit&& visit) const
    {
        const int zoom = MinValue(m_zoom, weather_radar::kMaxNativeZoom);
        const auto tileSpan = static_cast<double>(weather_radar::kTileSize) * (1 << (m_zoom - zoom));
        const int count = 1 << zoom;
        const double left = view.centerWorld.x - view.width * 0.5;
        const double top = view.centerWorld.y - view.height * 0.5;
        const int xFirst = static_cast<int>(std::floor(left / tileSpan));
        const int xEnd = static_cast<int>(std::ceil((left + view.width) / tileSpan));
        const int yFirst = MaxValue(0, static_cast<int>(std::floor(top / tileSpan)));
        const int yEnd = MinValue(count, static_cast<int>(std::ceil((top + view.height) / tileSpan)));
        for (int y = yFirst; y < yEnd; ++y) {
            const float sy = static_cast<float>(y * tileSpan - top);
            for (int x = xFirst; x < xEnd; ++x) {
                const float sx = static_cast<float>(x * tileSpan - left);
                visit(TileKey{ zoom, PositiveModulo(x, count), y, time },
                    D2D1::RectF(sx, sy, sx + static_cast<float>(tileSpan), sy + static_cast<float>(tileSpan)));
            }
        }
    }

    struct RadarPresentation
    {
        int64_t time = 0;
        bool loadingTiles = false;
    };

    RadarPresentation DrawWeatherRadar(const ViewState& view, bool interactive)
    {
        if (!m_showWeatherRadar || !m_rt)
            return {};

        const int64_t now = std::time(nullptr);
        const auto useTime = GetTickCount64();
        if (!interactive && m_latestRadarTime != m_displayedRadarTime &&
            weather_radar::IsFresh(m_latestRadarTime, now))
        {
            // Hold the last observation until the next set of visible tiles is ready.
            // On first load, allow tiles to appear progressively.
            bool anyReady = false;
            bool everythingReady = true;
            VisitVisibleRadarTiles(view, m_latestRadarTime, [&](const TileKey& key, const D2D1_RECT_F&) {
                if (PrepareTileBitmap(key, false, useTime)) {
                    anyReady = true;
                }
                else {
                    everythingReady = false;
                    RequestTile(key);
                }
            });
            if (anyReady && (everythingReady || !weather_radar::IsFresh(m_displayedRadarTime, now))) {
                m_displayedRadarTime = m_latestRadarTime;
                PruneRadarTiles();
            }
        }

        if (!weather_radar::IsFresh(m_displayedRadarTime, now))
            return {};

        RadarPresentation result{ m_displayedRadarTime };
        const bool loadTiles = !interactive && m_displayedRadarTime == m_latestRadarTime;
        VisitVisibleRadarTiles(view, result.time, [&](const TileKey& key, const D2D1_RECT_F& dest) {
            const auto bitmap = PrepareTileBitmap(key, !loadTiles, useTime);
            constexpr float opacity = 0.70f;
            if (bitmap) {
                m_rt->DrawBitmap(bitmap.Get(), dest, opacity, D2D1_BITMAP_INTERPOLATION_MODE_LINEAR);
            }
            else {
                if (loadTiles)
                    RequestTile(key);
                if (!TryDrawFallbackTile(key, dest, opacity))
                    result.loadingTiles = true;
            }
        });
        return result;
    }

    void DrawWeatherRadarStatus(const ViewState& view, const RadarPresentation& radar)
    {
        if (!m_showWeatherRadar || view.width < 210 || view.height < 112 ||
            !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        std::wstring label;
        if (radar.time != 0) {
            label = L"Weather radar  \u00b7  " + weather_radar::ObservationTimeUtc(radar.time);
            if (radar.loadingTiles)
                label += L"  \u00b7  Loading tiles";
            else if (m_radarCatalogFailed)
                label += L"  \u00b7  Update delayed";
        }
        else if (m_latestRadarTime != 0 && !weather_radar::IsFresh(m_latestRadarTime, std::time(nullptr))) {
            label = L"Weather radar  \u00b7  No recent observation";
        }
        else if (m_radarCatalogFailed && m_latestRadarTime == 0) {
            label = L"Weather radar  \u00b7  Feed unavailable";
        }
        else {
            label = L"Weather radar  \u00b7  Loading observation";
        }

        const float right = static_cast<float>(view.width) - 12.0f;
        const float bottom = static_cast<float>(view.height) - 47.0f;
        const float left = MaxValue(12.0f, right - 306.0f);
        const auto panel = D2D1::RectF(left, bottom - 61.0f, right, bottom);
        m_overlayUi.DrawGlassPanel(panel, 8.0f);
        m_overlayUi.DrawLabel(label, m_overlayUi.ControlFormat(),
            D2D1::RectF(left + 9.0f, panel.top + 5.0f, right - 9.0f, panel.top + 24.0f));
        m_overlayUi.DrawLabel(L"Satellite or model estimates where radar is missing",
            m_overlayUi.SmallFormat(), D2D1::RectF(left + 9.0f, panel.top + 24.0f, right - 9.0f, panel.top + 40.0f),
            m_overlayUi.MutedTextBrush());
        m_overlayUi.DrawLabel(L"LibreWXR  \u00b7  EUMETNET OPERA / Radar-DPC",
            m_overlayUi.SmallFormat(), D2D1::RectF(left + 9.0f, panel.top + 41.0f, right - 9.0f, bottom - 4.0f),
            m_overlayUi.MutedTextBrush());
    }



    static void DrawRoadDepictionStrokes(
        ID2D1RenderTarget* rt,
        ID2D1Factory* factory,
        ID2D1Brush* roadBrush,
        ID2D1Brush* casingBrush,
        ID2D1StrokeStyle* strokeStyle,
        const ViewState& view,
        int zoom,
        const std::shared_ptr<const std::vector<RoadDepictionRoute>>& roadRoutes,
        const std::unordered_set<std::wstring>& hiddenRoadDepictionIds)
    {
        if (!rt || !factory || !roadBrush || !casingBrush || !roadRoutes)
            return;

        const ViewState strokeView = BuildViewStateFromCenter(
            view.width, view.height, zoom, view.centerWorld, 8.0);
        ComPtr<ID2D1PathGeometry> geometry;
        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(factory->CreatePathGeometry(&geometry)) || FAILED(geometry->Open(&sink)))
            return;

        bool hasRoads = false;
        for (const RoadDepictionRoute& route : *roadRoutes) {
            if (IsRoadDepictionHiddenFast(hiddenRoadDepictionIds, route) ||
                !RoadRouteIntersectsView(strokeView, route, zoom))
                continue;

            const std::vector<GeoPoint>& points = RoadRoutePointsForZoom(route, zoom);
            bool runOpen = false;
            for (size_t i = 1; i < points.size(); ++i) {
                if (!RoadSegmentIntersectsView(strokeView, points[i - 1], points[i])) {
                    if (runOpen) {
                        sink->EndFigure(D2D1_FIGURE_END_OPEN);
                        runOpen = false;
                    }
                    continue;
                }
                if (!runOpen) {
                    sink->BeginFigure(GeoToScreenForZoom(strokeView, points[i - 1].lat, points[i - 1].lon, zoom),
                        D2D1_FIGURE_BEGIN_HOLLOW);
                    runOpen = true;
                    hasRoads = true;
                }
                sink->AddLine(GeoToScreenForZoom(strokeView, points[i].lat, points[i].lon, zoom));
            }
            if (runOpen)
                sink->EndFigure(D2D1_FIGURE_END_OPEN);
        }
        if (FAILED(sink->Close()) || !hasRoads)
            return;

        // Project each visible road once. Draw rounded runs in two passes so
        // no casing end cap can cover the pale centre of a neighbouring link.
        rt->DrawGeometry(geometry.Get(), casingBrush, zoom >= 8 ? 7.0f : 5.0f, strokeStyle);
        rt->DrawGeometry(geometry.Get(), roadBrush, zoom >= 8 ? 4.0f : 3.0f, strokeStyle);
    }

    static void DrawWorkerRoadDepictionLines(
        ID2D1RenderTarget* rt,
        ID2D1Brush* roadBrush,
        ID2D1Brush* casingBrush,
        const ViewState& view,
        int zoom,
        const std::shared_ptr<const std::vector<RoadDepictionRoute>>& roadRoutes,
        const std::unordered_set<std::wstring>& hiddenRoadDepictionIds)
    {
        if (!rt)
            return;
        ComPtr<ID2D1Factory> factory;
        ComPtr<ID2D1StrokeStyle> strokeStyle;
        rt->GetFactory(factory.GetAddressOf());
        if (factory)
            CreateRoundedRoadStrokeStyle(factory.Get(), strokeStyle.GetAddressOf());
        DrawRoadDepictionStrokes(rt, factory.Get(), roadBrush, casingBrush, strokeStyle.Get(), view,
            zoom, roadRoutes, hiddenRoadDepictionIds);
    }

    void DrawRoadDepictionLines(const ViewState& view)
    {
        if (!m_showRoadDepictions)
            return;

        DrawRoadDepictionStrokes(m_rt.Get(), g_d2dFactory.Get(), m_roadBrush.Get(), m_roadCasingBrush.Get(),
            m_roadStrokeStyle.Get(), view, m_zoom, m_roadDepictionRoutes, m_normalizedHiddenRoadDepictionIds);
    }

    static bool ClipRoadLabelSegmentToRect(
        float ax,
        float ay,
        float bx,
        float by,
        const D2D1_RECT_F& rect,
        float& tMin,
        float& tMax)
    {
        tMin = 0.0f;
        tMax = 1.0f;
        const float dx = bx - ax;
        const float dy = by - ay;
        const auto clip = [&](float p, float q) {
            if (std::abs(p) <= 1e-6f)
                return q >= 0.0f;

            const float ratio = q / p;
            if (p < 0.0f) {
                if (ratio > tMax)
                    return false;
                tMin = MaxValue(tMin, ratio);
            }
            else {
                if (ratio < tMin)
                    return false;
                tMax = MinValue(tMax, ratio);
            }
            return true;
        };

        return clip(-dx, ax - rect.left) &&
            clip(dx, rect.right - ax) &&
            clip(-dy, ay - rect.top) &&
            clip(dy, rect.bottom - ay) &&
            tMin <= tMax;
    }

    void RebuildRoadLabelGeometryCaches()
    {
        // The path used to place a label only changes at the road geometry's
        // detail thresholds, not at every wheel step or viewport resize.
        for (int detailZoom : { 7, 10, 13, 14 })
            BuildRoadLabelGroups(detailZoom, m_roadLabelGroupsByDetail[RoadDepictionDetailLevel(detailZoom)]);
    }

    void BuildRoadLabelGroups(int detailZoom, std::vector<CachedRoadLabelGroup>& groups)
    {
        groups.clear();
        if (!m_roadDepictionRoutes)
            return;

        std::unordered_map<std::wstring, size_t> groupIndices;
        groupIndices.reserve(32);
        groups.reserve(32);
        const double worldSize = WorldPixelSizeForZoom(0);
        const double halfWorldSize = worldSize * 0.5;

        for (const RoadDepictionRoute& route : *m_roadDepictionRoutes) {
            if (IsRoadDepictionHiddenFast(m_normalizedHiddenRoadDepictionIds, route))
                continue;

            std::wstring labelKey = !route.normalizedLabel.empty()
                ? route.normalizedLabel
                : ToLower(route.label);
            if (labelKey.empty() || route.label.empty())
                continue;

            auto inserted = groupIndices.emplace(labelKey, groups.size());
            if (inserted.second) {
                CachedRoadLabelGroup group;
                group.key = labelKey;
                group.label = route.label;
                groups.push_back(std::move(group));
            }

            CachedRoadLabelGroup& group = groups[inserted.first->second];
            const std::vector<GeoPoint>& points = RoadRoutePointsForZoom(route, detailZoom);
            if (points.size() < 2)
                continue;
            WorldPoint previous = GeoToWorld(points.front().lat, points.front().lon, 0);
            for (size_t i = 1; i < points.size(); ++i) {
                const WorldPoint a = previous;
                WorldPoint b = GeoToWorld(points[i].lat, points[i].lon, 0);
                previous = b;
                const double segmentDx = b.x - a.x;
                if (segmentDx > halfWorldSize)
                    b.x -= worldSize;
                else if (segmentDx < -halfWorldSize)
                    b.x += worldSize;

                if (std::isfinite(a.x) && std::isfinite(a.y) &&
                    std::isfinite(b.x) && std::isfinite(b.y) &&
                    (a.x != b.x || a.y != b.y))
                {
                    group.segments.push_back({ a, b });
                }
            }
        }

        groups.erase(
            std::remove_if(
                groups.begin(),
                groups.end(),
                [](const CachedRoadLabelGroup& group) { return group.segments.empty(); }),
            groups.end());
    }

    void DrawRoadLabelPlacement(
        const CachedRoadLabelPlacement& placement,
        const D2D1_RECT_F& badgeRect)
    {
        if (!m_rt)
            return;

        const bool motorway = !placement.key.empty() &&
            (placement.key.front() == L'm' || placement.key.find(L"(m)") != std::wstring::npos);
        const bool primaryRoad = !placement.key.empty() && placement.key.front() == L'a';
        ID2D1Brush* fillBrush = motorway
            ? static_cast<ID2D1Brush*>(m_motorwayRoadLabelBrush.Get())
            : primaryRoad
            ? static_cast<ID2D1Brush*>(m_primaryRoadLabelBrush.Get())
            : static_cast<ID2D1Brush*>(m_otherRoadLabelBrush.Get());
        if (!fillBrush)
            fillBrush = m_panelBrush.Get();

        const D2D1_RECT_F shadowRect = D2D1::RectF(
            badgeRect.left + 1.5f,
            badgeRect.top + 2.0f,
            badgeRect.right + 1.5f,
            badgeRect.bottom + 2.0f);
        m_rt->FillRoundedRectangle(D2D1::RoundedRect(shadowRect, 4.5f, 4.5f), m_panelBrush.Get());
        const D2D1_ROUNDED_RECT badge = D2D1::RoundedRect(badgeRect, 4.5f, 4.5f);
        m_rt->FillRoundedRectangle(badge, fillBrush);
        m_rt->DrawRoundedRectangle(badge, m_textBrush.Get(), 1.2f);
        m_rt->DrawTextW(
            placement.label.c_str(),
            static_cast<UINT32>(placement.label.size()),
            m_compactMapLabelTextFormat.Get(),
            badgeRect,
            m_textBrush.Get(),
            D2D1_DRAW_TEXT_OPTIONS_CLIP);
    }

    void DrawRoadDepictionLabels(const ViewState& view, std::vector<D2D1_RECT_F>& occupiedRects)
    {
        if (!m_rt || !m_showRoadDepictions || !m_compactMapLabelTextFormat || !m_textBrush || !m_panelBrush ||
            m_zoom < 7)
            return;
        if (!m_roadDepictionRoutes)
            return;

        auto& cachedGroups = m_roadLabelGroupsByDetail[RoadDepictionDetailLevel(m_zoom)];

        struct LiveRoadLabelCandidate
        {
            D2D1_POINT_2F anchor{};
            float score = 0.0f;
        };

        struct LiveRoadLabelGroup
        {
            const CachedRoadLabelGroup* cached = nullptr;
            std::vector<LiveRoadLabelCandidate> candidates;
        };

        // Segment geometry and text measurements stay cached. Only this compact
        // nearest-point layout runs while panning, allowing each badge to slide
        // continuously along its road without rescanning the GeoJSON routes.
        constexpr size_t kMaxCandidatesPerRoad = 12;
        constexpr float kCandidateSeparationSq = 44.0f * 44.0f;
        const float centreX = static_cast<float>(view.width) * 0.5f;
        const float centreY = static_cast<float>(view.height) * 0.5f;
        const float badgeHeight = m_zoom >= 10 ? 23.0f : 21.0f;
        const double currentWorldSize = WorldPixelSizeForZoom(m_zoom);
        const double halfWorldSize = currentWorldSize * 0.5;
        const double cachePositionScale = currentWorldSize / WorldPixelSizeForZoom(0);
        std::vector<LiveRoadLabelGroup> groups;
        groups.reserve(cachedGroups.size());

        for (CachedRoadLabelGroup& cachedGroup : cachedGroups) {
            if (cachedGroup.badgeWidth <= 0.0f) {
                cachedGroup.badgeWidth = ClampValue(
                    MeasureMapTextWidth(cachedGroup.label, m_compactMapLabelTextFormat.Get(), 4000.0f) + 16.0f,
                    32.0f, 118.0f);
            }
            const float halfBadgeWidth = cachedGroup.badgeWidth * 0.5f;
            const float halfBadgeHeight = badgeHeight * 0.5f;
            const D2D1_RECT_F safeAnchorRect = D2D1::RectF(
                halfBadgeWidth + 4.0f,
                halfBadgeHeight + 4.0f,
                static_cast<float>(view.width) - halfBadgeWidth - 4.0f,
                static_cast<float>(view.height) - halfBadgeHeight - 4.0f);
            if (safeAnchorRect.right <= safeAnchorRect.left ||
                safeAnchorRect.bottom <= safeAnchorRect.top)
            {
                continue;
            }

            LiveRoadLabelGroup group;
            group.cached = &cachedGroup;
            group.candidates.reserve(kMaxCandidatesPerRoad);

            for (const CachedRoadLabelSegment& segment : cachedGroup.segments) {
                const double scaledAxWorld = segment.a.x * cachePositionScale;
                double axDelta = scaledAxWorld - view.centerWorld.x;
                if (axDelta > halfWorldSize)
                    axDelta -= currentWorldSize;
                else if (axDelta < -halfWorldSize)
                    axDelta += currentWorldSize;

                const float ax = centreX + static_cast<float>(axDelta);
                const float ay = centreY + static_cast<float>(
                    segment.a.y * cachePositionScale - view.centerWorld.y);
                const float bx = ax + static_cast<float>(
                    (segment.b.x - segment.a.x) * cachePositionScale);
                const float by = ay + static_cast<float>(
                    (segment.b.y - segment.a.y) * cachePositionScale);

                float tMin = 0.0f;
                float tMax = 1.0f;
                if (!ClipRoadLabelSegmentToRect(
                    ax, ay, bx, by, safeAnchorRect, tMin, tMax))
                {
                    continue;
                }

                const float segmentDx = bx - ax;
                const float segmentDy = by - ay;
                const float segmentLengthSq = segmentDx * segmentDx + segmentDy * segmentDy;
                if (segmentLengthSq <= 1e-5f)
                    continue;

                const float visibleFraction = tMax - tMin;
                const float visibleLengthSq = segmentLengthSq * visibleFraction * visibleFraction;
                const float lengthBonus = MinValue(visibleLengthSq, 2500.0f) * 0.12f;
                const float projectedT = ClampValue(
                    ((centreX - ax) * segmentDx + (centreY - ay) * segmentDy) /
                        segmentLengthSq,
                    tMin,
                    tMax);

                const auto considerCandidate = [&](float t) {
                    const D2D1_POINT_2F anchor = D2D1::Point2F(
                        ax + segmentDx * t,
                        ay + segmentDy * t);
                    const float dx = anchor.x - centreX;
                    const float dy = anchor.y - centreY;
                    const float score = dx * dx + dy * dy - lengthBonus;

                    for (LiveRoadLabelCandidate& existing : group.candidates) {
                        const float candidateDx = existing.anchor.x - anchor.x;
                        const float candidateDy = existing.anchor.y - anchor.y;
                        if (candidateDx * candidateDx + candidateDy * candidateDy < kCandidateSeparationSq) {
                            if (score < existing.score)
                                existing = { anchor, score };
                            return;
                        }
                    }

                    if (group.candidates.size() < kMaxCandidatesPerRoad) {
                        group.candidates.push_back({ anchor, score });
                        return;
                    }

                    auto worst = std::max_element(
                        group.candidates.begin(),
                        group.candidates.end(),
                        [](const LiveRoadLabelCandidate& left, const LiveRoadLabelCandidate& right) {
                            return left.score < right.score;
                        });
                    if (worst != group.candidates.end() && score < worst->score)
                        *worst = { anchor, score };
                };

                considerCandidate(projectedT);
                if (visibleLengthSq >= kCandidateSeparationSq) {
                    considerCandidate(tMin);
                    considerCandidate(tMax);
                }
            }

            if (group.candidates.empty())
                continue;
            std::sort(
                group.candidates.begin(),
                group.candidates.end(),
                [](const LiveRoadLabelCandidate& left, const LiveRoadLabelCandidate& right) {
                    return left.score < right.score;
                });
            groups.push_back(std::move(group));
        }

        std::stable_sort(
            groups.begin(),
            groups.end(),
            [](const LiveRoadLabelGroup& left, const LiveRoadLabelGroup& right) {
                if (left.candidates.front().score != right.candidates.front().score)
                    return left.candidates.front().score < right.candidates.front().score;
                return left.cached->key < right.cached->key;
            });

        occupiedRects.reserve(occupiedRects.size() + groups.size());
        for (const LiveRoadLabelGroup& group : groups) {
            const float badgeWidth = group.cached->badgeWidth;
            D2D1_RECT_F badgeRect{};
            D2D1_RECT_F collisionRect{};
            bool foundPlacement = false;
            for (const LiveRoadLabelCandidate& candidate : group.candidates) {
                badgeRect = D2D1::RectF(
                    candidate.anchor.x - badgeWidth * 0.5f,
                    candidate.anchor.y - badgeHeight * 0.5f,
                    candidate.anchor.x + badgeWidth * 0.5f,
                    candidate.anchor.y + badgeHeight * 0.5f);
                collisionRect = D2D1::RectF(
                    badgeRect.left - 4.0f,
                    badgeRect.top - 4.0f,
                    badgeRect.right + 4.0f,
                    badgeRect.bottom + 4.0f);
                const bool collides = std::any_of(
                    occupiedRects.begin(),
                    occupiedRects.end(),
                    [&](const D2D1_RECT_F& occupied) { return RectsIntersect(collisionRect, occupied); });
                if (!collides) {
                    foundPlacement = true;
                    break;
                }
            }
            if (!foundPlacement)
                continue;

            CachedRoadLabelPlacement placement;
            placement.key = group.cached->key;
            placement.label = group.cached->label;
            placement.badgeRect = badgeRect;
            placement.collisionRect = collisionRect;
            occupiedRects.push_back(collisionRect);
            DrawRoadLabelPlacement(placement, placement.badgeRect);
        }
    }

    void DrawCityAnchors(const ViewState& view, std::vector<D2D1_RECT_F>& occupiedRects)
    {
        if (!m_rt || !m_showAreaLabels || !m_textBrush || !m_panelBrush ||
            !m_areaLabelBrush || !m_areaLabelGlowBrush || !m_areaLabelBackgroundBrush || !m_areaLabelTextBrush)
            return;

        struct CityAnchor
        {
            const wchar_t* name;
            GeoPoint point;
        };

        static const CityAnchor cities[] = {
            { L"London", { 51.5074, -0.1278 } },
            { L"Birmingham", { 52.4862, -1.8904 } },
            { L"Manchester", { 53.4808, -2.2426 } },
            { L"Leeds", { 53.8008, -1.5491 } },
            { L"Edinburgh", { 55.9533, -3.1883 } },
            { L"Cardiff", { 51.4816, -3.1791 } },
            { L"Portsmouth", { 50.8198, -1.0880 } },
            { L"Newcastle", { 54.9783, -1.6178 } }
        };

        const int width = view.width;
        const int height = view.height;

        for (size_t cityIndex = 0; cityIndex < _countof(cities); ++cityIndex) {
            const CityAnchor& city = cities[cityIndex];
            if (!IsGeoPointInView(view, city.point.lat, city.point.lon))
                continue;

            D2D1_POINT_2F p = GeoToScreen(view, city.point.lat, city.point.lon);
            if (p.x < -16.0f || p.y < -16.0f || p.x > width + 16.0f || p.y > height + 16.0f)
                continue;

            if (m_zoom >= 6 && m_areaLabelTextFormat) {
                const std::wstring label(city.name);
                const float labelHeight = 20.0f;
                float& cachedTextWidth = m_cityLabelTextWidths[cityIndex];
                if (cachedTextWidth <= 0.0f) {
                    cachedTextWidth = MeasureMapTextWidth(
                        label, m_areaLabelTextFormat.Get(), 4000.0f);
                }
                const float labelWidth = ClampValue(
                    cachedTextWidth + 16.0f,
                    46.0f,
                    132.0f);
                constexpr float markerGap = 11.0f;
                const D2D1_RECT_F candidates[] = {
                    D2D1::RectF(p.x + markerGap, p.y - labelHeight * 0.5f,
                        p.x + markerGap + labelWidth, p.y + labelHeight * 0.5f),
                    D2D1::RectF(p.x - markerGap - labelWidth, p.y - labelHeight * 0.5f,
                        p.x - markerGap, p.y + labelHeight * 0.5f),
                    D2D1::RectF(p.x - labelWidth * 0.5f, p.y - markerGap - labelHeight,
                        p.x + labelWidth * 0.5f, p.y - markerGap),
                    D2D1::RectF(p.x - labelWidth * 0.5f, p.y + markerGap,
                        p.x + labelWidth * 0.5f, p.y + markerGap + labelHeight)
                };

                D2D1_RECT_F labelRect{};
                D2D1_RECT_F collisionRect{};
                float bestOverlap = std::numeric_limits<float>::max();
                bool foundPlacement = false;
                for (const D2D1_RECT_F& rawCandidate : candidates) {
                    const D2D1_RECT_F candidate = ClampRectToView(rawCandidate, view);
                    const D2D1_RECT_F candidateCollision = D2D1::RectF(
                        candidate.left - 3.0f,
                        candidate.top - 3.0f,
                        candidate.right + 3.0f,
                        candidate.bottom + 3.0f);

                    float overlap = 0.0f;
                    for (const D2D1_RECT_F& occupied : occupiedRects)
                        overlap += RectIntersectionArea(candidateCollision, occupied);
                    if (overlap < bestOverlap) {
                        bestOverlap = overlap;
                        labelRect = candidate;
                        collisionRect = candidateCollision;
                    }
                    if (overlap <= 0.0f) {
                        foundPlacement = true;
                        break;
                    }
                }
                if (!foundPlacement)
                    foundPlacement = bestOverlap < std::numeric_limits<float>::max();

                if (foundPlacement) {
                    occupiedRects.push_back(collisionRect);
                    const D2D1_POINT_2F connectorEnd = D2D1::Point2F(
                        ClampValue(p.x, labelRect.left, labelRect.right),
                        ClampValue(p.y, labelRect.top, labelRect.bottom));
                    m_rt->DrawLine(p, connectorEnd, m_areaLabelBrush.Get(), 1.0f, m_roadStrokeStyle.Get());

                    const D2D1_ROUNDED_RECT nameplate = D2D1::RoundedRect(labelRect, 7.0f, 7.0f);
                    m_rt->FillRoundedRectangle(nameplate, m_areaLabelBackgroundBrush.Get());
                    m_rt->DrawRoundedRectangle(nameplate, m_areaLabelBrush.Get(), 0.9f);
                    m_rt->DrawTextW(
                        label.c_str(),
                        static_cast<UINT32>(label.size()),
                        m_areaLabelTextFormat.Get(),
                        labelRect,
                        m_areaLabelTextBrush.Get(),
                        D2D1_DRAW_TEXT_OPTIONS_CLIP);
                }
            }

            // A concentric target reads as a named place rather than an incident pin.
            m_rt->FillEllipse(D2D1::Ellipse(p, 7.0f, 7.0f), m_areaLabelGlowBrush.Get());
            m_rt->FillEllipse(D2D1::Ellipse(p, 4.5f, 4.5f), m_areaLabelTextBrush.Get());
            m_rt->FillEllipse(D2D1::Ellipse(p, 2.3f, 2.3f), m_areaLabelBrush.Get());
            m_rt->DrawEllipse(D2D1::Ellipse(p, 4.5f, 4.5f), m_areaLabelBrush.Get(), 0.9f);
        }
    }

    void DrawNotes(const ViewState& view)
    {
        if (!m_rt)
            return;

        for (size_t noteIndex = 0; noteIndex < m_notes.size(); ++noteIndex) {
            if (m_noteEditorMode == NoteEditorMode::Edit && m_noteEditorIndex == noteIndex)
                continue;
            const auto& note = m_notes[noteIndex];
            std::wstring text;
            float bubbleHeight = 0.0f;
            VisitVisibleNoteAnchors(view, note.latitude, note.longitude, [&](D2D1_POINT_2F p, double) {
                if (bubbleHeight == 0.0f) {
                    text = NoteDisplayText(note);
                    bubbleHeight = NoteBubbleHeightForText(text);
                }
                const auto bubbleRect = BuildNoteBubbleRect(view, p, kNoteBubbleWidth, bubbleHeight);
                const auto textRect = D2D1::RectF(bubbleRect.left + 14.0f, bubbleRect.top + 10.0f, bubbleRect.right - 30.0f, bubbleRect.bottom - 8.0f);
                const auto bubble = D2D1::RoundedRect(bubbleRect, 10.0f, 10.0f);
                m_rt->DrawLine(p, NoteBubbleAttachment(bubbleRect, p), m_noteBrush.Get(), 2.0f);
                m_rt->FillEllipse(D2D1::Ellipse(p, 8.0f, 8.0f), m_noteBrush.Get());
                m_rt->FillRoundedRectangle(bubble, m_panelBrush.Get());
                m_rt->DrawRoundedRectangle(bubble, m_noteBrush.Get(), 1.5f);
                const auto closeRect = BuildNoteCloseRect(bubbleRect);
                const auto c = D2D1::Point2F((closeRect.left + closeRect.right) * 0.5f, (closeRect.top + closeRect.bottom) * 0.5f);
                m_rt->DrawEllipse(D2D1::Ellipse(c, 8.0f, 8.0f), m_noteBrush.Get(), 1.2f);
                m_rt->DrawLine(D2D1::Point2F(c.x - 4.0f, c.y - 4.0f), D2D1::Point2F(c.x + 4.0f, c.y + 4.0f), m_textBrush.Get(), 1.6f);
                m_rt->DrawLine(D2D1::Point2F(c.x + 4.0f, c.y - 4.0f), D2D1::Point2F(c.x - 4.0f, c.y + 4.0f), m_textBrush.Get(), 1.6f);
                if (m_noteTextFormat && !text.empty())
                    m_rt->DrawTextW(text.c_str(), static_cast<UINT32>(text.size()), m_noteTextFormat.Get(), textRect, m_textBrush.Get(), D2D1_DRAW_TEXT_OPTIONS_CLIP);
                return false;
            });
        }
    }

    void DrawNoteEditor(const ViewState& view)
    {
        if (m_noteEditorMode == NoteEditorMode::None || !m_rt)
            return;

        const D2D1_POINT_2F anchor = NoteEditorAnchor(view);
        const D2D1_RECT_F rect = BuildNoteEditorRect(view);
        m_rt->DrawLine(anchor, NoteBubbleAttachment(rect, anchor), m_noteBrush.Get(), 2.0f);
        m_rt->FillEllipse(D2D1::Ellipse(anchor, 8.0f, 8.0f), m_noteBrush.Get());

        D2D1_ROUNDED_RECT bubble = D2D1::RoundedRect(rect, 12.0f, 12.0f);
        m_rt->FillRoundedRectangle(bubble, m_panelBrush.Get());
        m_rt->DrawRoundedRectangle(bubble, m_noteBrush.Get(), 1.7f);

        const std::wstring title = m_noteEditorMode == NoteEditorMode::New ? L"New map note" : L"Edit map note";
        D2D1_RECT_F titleRect = D2D1::RectF(rect.left + 14.0f, rect.top + 10.0f, rect.right - 38.0f, rect.top + 34.0f);
        m_overlayUi.DrawLabel(title, m_overlayUi.TitleFormat(), titleRect);

        D2D1_RECT_F closeRect = BuildNoteCloseRect(rect);
        OverlayButton closeButton = MakeOverlayButton(L"x", closeRect);
        m_overlayUi.DrawButton(closeButton);

        OverlayTextBox textBox;
        textBox.text = m_noteEditorText;
        textBox.placeholder = L"Type note text here...";
        textBox.bounds = D2D1::RectF(rect.left + 12.0f, rect.top + 42.0f, rect.right - 12.0f, rect.bottom - 54.0f);
        textBox.focused = m_overlayInputFocus == OverlayInputFocus::NoteEditor;
        m_overlayUi.DrawTextBox(textBox);

        const bool showCaret = (GetTickCount64() / 550) % 2 == 0;
        if (textBox.focused && showCaret && m_noteEditorText.empty()) {
            const float caretTop = textBox.bounds.top + 10.0f;
            const float caretBottom = MinValue(textBox.bounds.bottom - 10.0f, caretTop + 22.0f);
            m_rt->DrawLine(
                D2D1::Point2F(textBox.bounds.left + 10.0f, caretTop),
                D2D1::Point2F(textBox.bounds.left + 10.0f, caretBottom),
                m_overlayUi.AccentBrush(),
                1.4f);
        }

        OverlayButton saveButton = MakeOverlayButton(L"Save", D2D1::RectF(rect.right - 156.0f, rect.bottom - 42.0f, rect.right - 84.0f, rect.bottom - 12.0f));
        m_overlayUi.DrawButton(saveButton);

        OverlayButton cancelButton = MakeOverlayButton(L"Cancel", D2D1::RectF(rect.right - 78.0f, rect.bottom - 42.0f, rect.right - 12.0f, rect.bottom - 12.0f));
        m_overlayUi.DrawButton(cancelButton);
    }

    void DrawMapControls()
    {
        if (!m_rt || !m_showToolbarPanel)
            return;

        const D2D1_RECT_F panel = BuildToolbarPanelRect();
        m_overlayUi.DrawGlassPanel(panel, 10.0f);
        m_overlayUi.DrawLabel(
            L"Map Controls",
            m_overlayUi.TitleFormat(),
            D2D1::RectF(panel.left + 12.0f, panel.top + 11.0f, BuildToolbarCloseButtonRect().left - 6.0f, panel.top + 34.0f));
        m_overlayUi.DrawButton(MakeOverlayButton(L"X", BuildToolbarCloseButtonRect()));

        m_overlayUi.DrawButton(MakeOverlayButton(L"Fit Alerts", BuildFitAlertsButtonRect()));
        m_overlayUi.DrawButton(MakeOverlayButton(L"Reset View", BuildResetViewButtonRect()));

        m_overlayUi.DrawLabel(
            L"Map Display",
            m_overlayUi.SmallFormat(),
            D2D1::RectF(panel.left + 12.0f, panel.top + 77.0f, panel.right - 12.0f, panel.top + 92.0f),
            m_overlayUi.MutedTextBrush());
        OverlayButton ukButton = MakeOverlayButton(L"UK", BuildMapDisplayUkButtonRect());
        ukButton.hot = ukButton.hot || !m_displayWorldMap;
        m_overlayUi.DrawButton(ukButton);
        OverlayButton worldButton = MakeOverlayButton(L"World", BuildMapDisplayWorldButtonRect());
        worldButton.hot = worldButton.hot || m_displayWorldMap;
        m_overlayUi.DrawButton(worldButton);
    }

    void DrawMapChrome()
    {
        if (!m_rt)
            return;

        RECT rc{};
        GetClientRect(m_hwnd, &rc);
        float width = static_cast<float>(rc.right - rc.left);
        float height = static_cast<float>(rc.bottom - rc.top);

        float scaleW = ClampValue(width / static_cast<float>(m_zoom + 2), 70.0f, 180.0f);
        D2D1_POINT_2F a = D2D1::Point2F(width - scaleW - 34.0f, height - 34.0f);
        D2D1_POINT_2F b = D2D1::Point2F(width - 34.0f, height - 34.0f);
        m_rt->DrawLine(a, b, m_panelBrush.Get(), 5.0f);
        m_rt->DrawLine(a, b, m_textBrush.Get(), 2.0f);
    }

    void UpdateFpsSample()
    {
        if (!m_showFpsCounter)
            return;

        const ULONGLONG now = GetTickCount64();
        if (m_fpsLastSampleMs == 0)
            m_fpsLastSampleMs = now;

        ++m_fpsFrameCount;
        const ULONGLONG elapsed = now - m_fpsLastSampleMs;
        if (elapsed >= 500) {
            m_fpsValue = static_cast<double>(m_fpsFrameCount) * 1000.0 / static_cast<double>(elapsed);
            m_fpsFrameCount = 0;
            m_fpsLastSampleMs = now;
        }
    }

    D2D1_RECT_F BuildFpsCounterRect(const ViewState& view) const
    {
        const D2D1_RECT_F rect = D2D1::RectF(
            18.0f + m_fpsCounterOffsetX,
            18.0f + m_fpsCounterOffsetY,
            76.0f + m_fpsCounterOffsetX,
            46.0f + m_fpsCounterOffsetY);
        return ClampRectToView(AvoidActiveNotification(rect), view);
    }

    bool HitFpsCounterInterface(int x, int y) const
    {
        return m_showFpsCounter && PointInRect(x, y, BuildFpsCounterRect(BuildViewState()));
    }

    bool HandleFpsCounterPointerDown(int x, int y)
    {
        if (!HitFpsCounterInterface(x, y))
            return false;
        ClearOverlayInputFocus();
        SetCapture(m_hwnd);
        m_draggingFpsCounter = true;
        m_notificationUiMouseDown = true;
        m_lastMouse = POINT{ x, y };
        return true;
    }

    void DrawFpsCounter()
    {
        if (!m_showFpsCounter || !m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;

        wchar_t buffer[48]{};
        swprintf_s(buffer, L"FPS %.0f", m_fpsValue);
        const D2D1_RECT_F rect = BuildFpsCounterRect(BuildViewState());
        m_overlayUi.DrawGlassPanel(rect, 8.0f);
        m_overlayUi.DrawLabel(buffer, m_overlayUi.ControlFormat(), D2D1::RectF(rect.left + 9.0f, rect.top + 6.0f, rect.right - 8.0f, rect.bottom - 5.0f));
    }

    D2D1_RECT_F BuildCommsIndicatorRect(const ViewState& view) const
    {
        const float baseTop = m_showFpsCounter ? 54.0f : 18.0f;
        const D2D1_RECT_F rect = D2D1::RectF(
            18.0f + m_commsIndicatorOffsetX,
            baseTop + m_commsIndicatorOffsetY,
            76.0f + m_commsIndicatorOffsetX,
            baseTop + 58.0f + m_commsIndicatorOffsetY);
        return ClampRectToView(AvoidActiveNotification(rect), view);
    }

    std::array<D2D1_RECT_F, 4> BuildCommsIndicatorCells(const ViewState& view) const
    {
        const D2D1_RECT_F panel = BuildCommsIndicatorRect(view);
        constexpr float pad = 6.0f;
        constexpr float gap = 4.0f;
        const float width = (panel.right - panel.left - pad * 2.0f - gap) * 0.5f;
        const float height = (panel.bottom - panel.top - pad * 2.0f - gap) * 0.5f;
        return {
            D2D1::RectF(panel.left + pad, panel.top + pad, panel.left + pad + width, panel.top + pad + height),
            D2D1::RectF(panel.left + pad + width + gap, panel.top + pad, panel.right - pad, panel.top + pad + height),
            D2D1::RectF(panel.left + pad, panel.top + pad + height + gap, panel.left + pad + width, panel.bottom - pad),
            D2D1::RectF(panel.left + pad + width + gap, panel.top + pad + height + gap, panel.right - pad, panel.bottom - pad)
        };
    }

    bool HitCommsIndicatorInterface(int x, int y) const
    {
        return m_showCommsIndicator && PointInRect(x, y, BuildCommsIndicatorRect(BuildViewState()));
    }

    bool HandleCommsIndicatorPointerDown(int x, int y)
    {
        if (!HitCommsIndicatorInterface(x, y))
            return false;
        ClearOverlayInputFocus();
        SetCapture(m_hwnd);
        m_draggingCommsIndicator = true;
        m_notificationUiMouseDown = true;
        m_lastMouse = POINT{ x, y };
        return true;
    }

    void ClampFpsCounterOffsets(const ViewState& view)
    {
        const float left = ClampValue(18.0f + m_fpsCounterOffsetX, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.width) - kOverlayUiMargin - 58.0f));
        const float top = ClampValue(18.0f + m_fpsCounterOffsetY, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.height) - kOverlayUiMargin - 28.0f));
        m_fpsCounterOffsetX = left - 18.0f;
        m_fpsCounterOffsetY = top - 18.0f;
    }

    void ClampCommsIndicatorOffsets(const ViewState& view)
    {
        const float baseTop = m_showFpsCounter ? 54.0f : 18.0f;
        const float left = ClampValue(18.0f + m_commsIndicatorOffsetX, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.width) - kOverlayUiMargin - 58.0f));
        const float top = ClampValue(baseTop + m_commsIndicatorOffsetY, kOverlayUiMargin,
            MaxValue(kOverlayUiMargin, static_cast<float>(view.height) - kOverlayUiMargin - 58.0f));
        m_commsIndicatorOffsetX = left - 18.0f;
        m_commsIndicatorOffsetY = top - baseTop;
    }

    void DrawCommsIndicator(const ViewState& view)
    {
        if (!m_showCommsIndicator || !m_rt || !m_overlayUi.EnsureResources(m_rt.Get(), g_dwriteFactory.Get()))
            return;
        const D2D1_RECT_F panel = BuildCommsIndicatorRect(view);
        m_overlayUi.DrawGlassPanel(panel, 7.0f);
        const auto cells = BuildCommsIndicatorCells(view);
        const wchar_t* labels[] = { L"H", L"M", L"C", L"R" };
        const bool unread = !m_privateMessageUnreadCounts.empty();
        const bool flash = unread && ((GetTickCount64() / 420) % 2 == 0);
        for (size_t i = 0; i < cells.size(); ++i) {
            OverlayButton button = MakeOverlayButton(labels[i], cells[i], true);
            if (i == 2 && unread)
                button.hot = button.hot || flash;
            m_overlayUi.DrawButton(button);
        }
    }

    void TraceSlowPaintStage(const wchar_t* stage, double elapsedMs, bool interactive)
    {
        static const double thresholdMs = []() -> double {
            wchar_t configured[16]{};
            const DWORD length = GetEnvironmentVariableW(
                L"ERC_MAP_TRACE_PAINT_MS",
                configured,
                static_cast<DWORD>(_countof(configured)));
            if (length > 0 && length < _countof(configured)) {
                const int parsed = _wtoi(configured);
                if (parsed > 0)
                    return static_cast<double>(parsed);
            }
            return 80.0;
            }();

        if (elapsedMs < thresholdMs)
            return;

        wchar_t buffer[256]{};
        swprintf_s(
            buffer,
            L"ERC Tools map slow paint: %s took %.3f ms (zoom=%d, world=%d, interactive=%d)\n",
            stage,
            elapsedMs,
            m_zoom,
            m_displayWorldMap ? 1 : 0,
            interactive ? 1 : 0);

        // Low-threshold profiling can produce several stage records per frame.
        // Send those records to the debugger as one message after TotalPaint has
        // been measured so the debug channel itself cannot inflate stage timing.
        if (thresholdMs < 80.0) {
            m_diagnosticPaintTrace += buffer;
            if (wcscmp(stage, L"TotalPaint") == 0) {
                OutputDebugStringW(m_diagnosticPaintTrace.c_str());
                m_diagnosticPaintTrace.clear();
            }
            return;
        }
        OutputDebugStringW(buffer);
    }


    bool GetSceneCachePlacement(const ViewState& view, bool allowScaled, D2D1_RECT_F& dest, double& scale) const
    {
        if (!m_sceneBitmap || m_sceneBitmapWidth <= 0 || m_sceneBitmapHeight <= 0)
            return false;
        if (m_sceneViewportWidth != view.width || m_sceneViewportHeight != view.height)
            return false;

        const int zoomDelta = m_zoom - m_sceneBitmapZoom;
        if (zoomDelta != 0) {
            if (!allowScaled)
                return false;
            if (std::abs(zoomDelta) > kSceneCacheMaxScaledZoomDelta)
                return false;
        }

        scale = std::ldexp(1.0, zoomDelta);
        if (!std::isfinite(scale) || scale <= 0.0)
            return false;

        const double cacheCenterX = std::ldexp(m_sceneBitmapCenterWorld.x, zoomDelta);
        const double cacheCenterY = std::ldexp(m_sceneBitmapCenterWorld.y, zoomDelta);

        const double worldSize = 256.0 * static_cast<double>(1 << m_zoom);
        double dx = cacheCenterX - view.centerWorld.x;
        if (dx > worldSize * 0.5)
            dx -= worldSize;
        else if (dx < -worldSize * 0.5)
            dx += worldSize;

        const double dy = cacheCenterY - view.centerWorld.y;
        const float scaledWidth = static_cast<float>(m_sceneBitmapWidth * scale);
        const float scaledHeight = static_cast<float>(m_sceneBitmapHeight * scale);
        const float centerX = static_cast<float>(view.width * 0.5 + dx);
        const float centerY = static_cast<float>(view.height * 0.5 + dy);
        dest = D2D1::RectF(
            centerX - scaledWidth * 0.5f,
            centerY - scaledHeight * 0.5f,
            centerX + scaledWidth * 0.5f,
            centerY + scaledHeight * 0.5f);
        return true;
    }

    bool SceneCacheCoversView(const ViewState& view, const D2D1_RECT_F& dest) const
    {
        return dest.left <= 0.0f &&
            dest.top <= 0.0f &&
            dest.right >= static_cast<float>(view.width) &&
            dest.bottom >= static_cast<float>(view.height);
    }

    bool SceneCacheResultCoversView(const SceneCacheBuildResult& result, const ViewState& view) const
    {
        if (result.cacheWidth <= 0 ||
            result.cacheHeight <= 0 ||
            result.viewportWidth != view.width ||
            result.viewportHeight != view.height ||
            result.zoom != m_zoom)
        {
            return false;
        }

        const double worldSize = 256.0 * static_cast<double>(1 << m_zoom);
        double dx = result.centerWorld.x - view.centerWorld.x;
        if (dx > worldSize * 0.5)
            dx -= worldSize;
        else if (dx < -worldSize * 0.5)
            dx += worldSize;

        const double dy = result.centerWorld.y - view.centerWorld.y;
        const float centerX = static_cast<float>(view.width * 0.5 + dx);
        const float centerY = static_cast<float>(view.height * 0.5 + dy);
        const D2D1_RECT_F dest = D2D1::RectF(
            centerX - result.cacheWidth * 0.5f,
            centerY - result.cacheHeight * 0.5f,
            centerX + result.cacheWidth * 0.5f,
            centerY + result.cacheHeight * 0.5f);
        return SceneCacheCoversView(view, dest);
    }

    static bool BuildWorkerBoundaryGeometry(
        ID2D1Factory* factory,
        const std::vector<GeoPoint>& points,
        ComPtr<ID2D1PathGeometry>& geometry,
        double& geometryMinX,
        double& geometryMaxX,
        double& geometryMinY,
        double& geometryMaxY)
    {
        if (!factory || points.size() < 3)
            return false;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(factory->CreatePathGeometry(&geom)))
            return false;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return false;

        sink->SetFillMode(D2D1_FILL_MODE_ALTERNATE);

        constexpr double baseWorldSize = 256.0;
        constexpr double halfBaseWorld = baseWorldSize * 0.5;

        WorldPoint first = GeoToWorld(points[0].lat, points[0].lon, 0);
        double previousX = first.x;
        geometryMinX = geometryMaxX = first.x;
        geometryMinY = geometryMaxY = first.y;
        sink->BeginFigure(
            D2D1::Point2F(static_cast<float>(first.x), static_cast<float>(first.y)),
            D2D1_FIGURE_BEGIN_FILLED);

        const bool hasExplicitClose = points.size() > 1 && SameGeoPoint(points.front(), points.back());
        for (size_t i = 1; i < points.size(); ++i) {
            WorldPoint p = GeoToWorld(points[i].lat, points[i].lon, 0);
            while (p.x - previousX > halfBaseWorld)
                p.x -= baseWorldSize;
            while (p.x - previousX < -halfBaseWorld)
                p.x += baseWorldSize;
            previousX = p.x;

            geometryMinX = MinValue(geometryMinX, p.x);
            geometryMaxX = MaxValue(geometryMaxX, p.x);
            geometryMinY = MinValue(geometryMinY, p.y);
            geometryMaxY = MaxValue(geometryMaxY, p.y);
            sink->AddLine(D2D1::Point2F(static_cast<float>(p.x), static_cast<float>(p.y)));
        }

        sink->EndFigure(hasExplicitClose ? D2D1_FIGURE_END_OPEN : D2D1_FIGURE_END_CLOSED);
        if (FAILED(sink->Close()))
            return false;

        geometry = geom;
        return true;
    }

    static void DrawWorkerBoundaryRingFull(
        ID2D1RenderTarget* rt,
        ID2D1Factory* factory,
        ID2D1Brush* fillBrush,
        ID2D1Brush* strokeBrush,
        const std::vector<GeoPoint>& points,
        const ViewState& view,
        int zoom)
    {
        if (!rt || !factory || points.size() < 3)
            return;

        ComPtr<ID2D1PathGeometry> geometry;
        double geometryMinX = 0.0;
        double geometryMaxX = 0.0;
        double geometryMinY = 0.0;
        double geometryMaxY = 0.0;
        if (!BuildWorkerBoundaryGeometry(
            factory,
            points,
            geometry,
            geometryMinX,
            geometryMaxX,
            geometryMinY,
            geometryMaxY))
        {
            return;
        }

        const double scale = static_cast<double>(1 << zoom);
        const double worldSize = 256.0 * scale;
        const double viewLeft = view.centerWorld.x - view.width * 0.5;
        const double viewRight = view.centerWorld.x + view.width * 0.5;
        const double viewTop = view.centerWorld.y - view.height * 0.5;
        const double viewBottom = view.centerWorld.y + view.height * 0.5;
        const double geomTop = geometryMinY * scale;
        const double geomBottom = geometryMaxY * scale;
        if (geomBottom < viewTop - 4.0 || geomTop > viewBottom + 4.0)
            return;

        D2D1_MATRIX_3X2_F oldTransform{};
        rt->GetTransform(&oldTransform);

        const int minCopy = static_cast<int>(std::floor((viewLeft - geometryMaxX * scale) / worldSize)) - 1;
        const int maxCopy = static_cast<int>(std::ceil((viewRight - geometryMinX * scale) / worldSize)) + 1;
        for (int copy = minCopy; copy <= maxCopy; ++copy) {
            const double shiftX = static_cast<double>(copy) * worldSize;
            const double geomLeft = geometryMinX * scale + shiftX;
            const double geomRight = geometryMaxX * scale + shiftX;
            if (geomRight < viewLeft - 4.0 || geomLeft > viewRight + 4.0)
                continue;

            const double dx = -view.centerWorld.x + view.width * 0.5 + shiftX;
            const double dy = -view.centerWorld.y + view.height * 0.5;
            const D2D1_MATRIX_3X2_F transform = D2D1::Matrix3x2F(
                static_cast<float>(scale), 0.0f,
                0.0f, static_cast<float>(scale),
                static_cast<float>(dx), static_cast<float>(dy));
            rt->SetTransform(transform);

            if (fillBrush)
                rt->FillGeometry(geometry.Get(), fillBrush);
            if (strokeBrush) {
                const float strokeWidth = static_cast<float>(2.0 / MaxValue(scale, 1.0));
                rt->DrawGeometry(geometry.Get(), strokeBrush, strokeWidth);
            }
        }

        rt->SetTransform(oldTransform);
    }

    static void DrawWorkerWeatherWarningPolygon(
        ID2D1RenderTarget* rt,
        ID2D1Factory* factory,
        ID2D1Brush* fillBrush,
        ID2D1Brush* strokeBrush,
        const WeatherWarningPolygon& polygon,
        const ViewState& view,
        int zoom)
    {
        if (!rt || !fillBrush || !strokeBrush)
            return;

        CachedWeatherWarningPolygon projected;
        projected.vertices.reserve(polygon.exterior.size());
        projected.geometry = BuildWeatherWarningPolygonGeometry(factory, polygon,
            [&](const GeoPoint& point, bool) {
                return GeoToScreenForZoom(view, point.lat, point.lon, zoom);
            }, projected.vertices, &projected.ringEnds);
        if (!projected.geometry || FAILED(projected.geometry->GetBounds(nullptr, &projected.localBounds)))
            return;

        rt->SetTransform(D2D1::IdentityMatrix());
        DrawPreparedWeatherWarningPath(rt, factory, projected, D2D1::IdentityMatrix(), fillBrush, strokeBrush, 1.3f,
            D2D1::RectF(0.0f, 0.0f, static_cast<float>(view.width), static_cast<float>(view.height)));
    }

    static std::unique_ptr<SceneCacheBuildResult> RenderSceneCacheOnWorker(std::unique_ptr<SceneCacheBuildRequest> request)
    {
        auto result = std::make_unique<SceneCacheBuildResult>();
        if (!request)
            return result;

        result->generation = request->generation;
        result->zoom = request->zoom;
        result->cacheWidth = request->cacheWidth;
        result->cacheHeight = request->cacheHeight;
        result->viewportWidth = request->viewportWidth;
        result->viewportHeight = request->viewportHeight;
        result->displayWorldMap = request->displayWorldMap;
        result->centerWorld = request->centerWorld;

        HRESULT coHr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        const bool coInitialized = SUCCEEDED(coHr);

        ComPtr<ID2D1Factory> factory;
        HRESULT hr = D2D1CreateFactory(D2D1_FACTORY_TYPE_SINGLE_THREADED, IID_PPV_ARGS(&factory));
        if (SUCCEEDED(hr)) {
            ComPtr<IWICImagingFactory> wicFactory;
            hr = CoCreateInstance(
                CLSID_WICImagingFactory,
                nullptr,
                CLSCTX_INPROC_SERVER,
                IID_PPV_ARGS(&wicFactory));
            if (SUCCEEDED(hr) && wicFactory) {
                ComPtr<IWICBitmap> wicBitmap;
                hr = wicFactory->CreateBitmap(
                    static_cast<UINT>(request->cacheWidth),
                    static_cast<UINT>(request->cacheHeight),
                    GUID_WICPixelFormat32bppPBGRA,
                    WICBitmapCacheOnLoad,
                    &wicBitmap);
                if (SUCCEEDED(hr) && wicBitmap) {
                    D2D1_RENDER_TARGET_PROPERTIES props = D2D1::RenderTargetProperties(
                        D2D1_RENDER_TARGET_TYPE_DEFAULT,
                        D2D1::PixelFormat(DXGI_FORMAT_B8G8R8A8_UNORM, D2D1_ALPHA_MODE_PREMULTIPLIED),
                        96.0f,
                        96.0f);

                    ComPtr<ID2D1RenderTarget> rt;
                    hr = factory->CreateWicBitmapRenderTarget(wicBitmap.Get(), props, &rt);
                    if (SUCCEEDED(hr) && rt) {
                        ComPtr<ID2D1SolidColorBrush> fillBrush;
                        ComPtr<ID2D1SolidColorBrush> strokeBrush;
                        ComPtr<ID2D1SolidColorBrush> roadBrush;
                        ComPtr<ID2D1SolidColorBrush> roadCasingBrush;
                        rt->CreateSolidColorBrush(request->colours.land.D2DColour(), &fillBrush);
                        rt->CreateSolidColorBrush(request->colours.boundaries.D2DColour(), &strokeBrush);
                        if (request->includeRoadDepictions) {
                            rt->CreateSolidColorBrush(request->colours.roads.D2DColour(), &roadBrush);
                            rt->CreateSolidColorBrush(request->colours.roadOutline.D2DColour(), &roadCasingBrush);
                        }

                        rt->BeginDraw();
                        rt->SetTransform(D2D1::Matrix3x2F::Identity());
                        rt->Clear(D2D1::ColorF(0.0f, 0.0f, 0.0f, 0.0f));

                        for (const SceneCacheRingSnapshot& ring : request->rings) {
                            DrawWorkerBoundaryRingFull(
                                rt.Get(),
                                factory.Get(),
                                fillBrush.Get(),
                                strokeBrush.Get(),
                                ring.points,
                                request->boundaryView,
                                request->zoom);
                        }

                        if (request->includeRoadDepictions) {
                            DrawWorkerRoadDepictionLines(
                                rt.Get(),
                                roadBrush.Get(),
                                roadCasingBrush.Get(),
                                request->boundaryView,
                                request->zoom,
                                request->roadRoutes,
                                request->hiddenRoadDepictionIds);
                        }

                        hr = rt->EndDraw();
                        if (SUCCEEDED(hr)) {
                            WICRect rect{};
                            rect.X = 0;
                            rect.Y = 0;
                            rect.Width = request->cacheWidth;
                            rect.Height = request->cacheHeight;

                            ComPtr<IWICBitmapLock> lock;
                            hr = wicBitmap->Lock(&rect, WICBitmapLockRead, &lock);
                            if (SUCCEEDED(hr) && lock) {
                                UINT stride = 0;
                                UINT dataSize = 0;
                                BYTE* data = nullptr;
                                hr = lock->GetStride(&stride);
                                if (SUCCEEDED(hr))
                                    hr = lock->GetDataPointer(&dataSize, &data);
                                if (SUCCEEDED(hr) && data && stride >= static_cast<UINT>(request->cacheWidth * 4)) {
                                    const size_t rowBytes = static_cast<size_t>(request->cacheWidth) * 4;
                                    result->pixels.resize(rowBytes * static_cast<size_t>(request->cacheHeight));
                                    for (int y = 0; y < request->cacheHeight; ++y) {
                                        std::memcpy(
                                            result->pixels.data() + rowBytes * static_cast<size_t>(y),
                                            data + static_cast<size_t>(stride) * static_cast<size_t>(y),
                                            rowBytes);
                                    }
                                    result->success = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        if (coInitialized)
            CoUninitialize();
        return result;
    }

    static std::unique_ptr<SceneTileBuildResult> RenderSceneTileOnWorker(std::unique_ptr<SceneTileBuildRequest> request)
    {
        auto result = std::make_unique<SceneTileBuildResult>();
        if (!request)
            return result;

        result->key = request->key;
        result->generation = request->generation;
        result->tileSize = request->tileSize;

        HRESULT coHr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        const bool coInitialized = SUCCEEDED(coHr);

        ComPtr<ID2D1Factory> factory;
        HRESULT hr = D2D1CreateFactory(D2D1_FACTORY_TYPE_SINGLE_THREADED, IID_PPV_ARGS(&factory));
        if (SUCCEEDED(hr)) {
            ComPtr<IWICImagingFactory> wicFactory;
            hr = CoCreateInstance(
                CLSID_WICImagingFactory,
                nullptr,
                CLSCTX_INPROC_SERVER,
                IID_PPV_ARGS(&wicFactory));
            if (SUCCEEDED(hr) && wicFactory) {
                ComPtr<IWICBitmap> wicBitmap;
                hr = wicFactory->CreateBitmap(
                    static_cast<UINT>(request->tileSize),
                    static_cast<UINT>(request->tileSize),
                    GUID_WICPixelFormat32bppPBGRA,
                    WICBitmapCacheOnLoad,
                    &wicBitmap);
                if (SUCCEEDED(hr) && wicBitmap) {
                    D2D1_RENDER_TARGET_PROPERTIES props = D2D1::RenderTargetProperties(
                        D2D1_RENDER_TARGET_TYPE_DEFAULT,
                        D2D1::PixelFormat(DXGI_FORMAT_B8G8R8A8_UNORM, D2D1_ALPHA_MODE_PREMULTIPLIED),
                        96.0f,
                        96.0f);

                    ComPtr<ID2D1RenderTarget> rt;
                    hr = factory->CreateWicBitmapRenderTarget(wicBitmap.Get(), props, &rt);
                    if (SUCCEEDED(hr) && rt) {
                        ComPtr<ID2D1SolidColorBrush> fillBrush;
                        ComPtr<ID2D1SolidColorBrush> strokeBrush;
                        ComPtr<ID2D1SolidColorBrush> roadBrush;
                        ComPtr<ID2D1SolidColorBrush> roadCasingBrush;
                        rt->CreateSolidColorBrush(request->colours.land.D2DColour(), &fillBrush);
                        rt->CreateSolidColorBrush(request->colours.boundaries.D2DColour(), &strokeBrush);
                        if (request->includeRoadDepictions) {
                            rt->CreateSolidColorBrush(request->colours.roads.D2DColour(), &roadBrush);
                            rt->CreateSolidColorBrush(request->colours.roadOutline.D2DColour(), &roadCasingBrush);
                        }

                        rt->BeginDraw();
                        rt->SetTransform(D2D1::Matrix3x2F::Identity());
                        rt->Clear(D2D1::ColorF(0.0f, 0.0f, 0.0f, 0.0f));

                        for (const SceneCacheRingSnapshot& ring : request->rings) {
                            DrawWorkerBoundaryRingFull(
                                rt.Get(),
                                factory.Get(),
                                fillBrush.Get(),
                                strokeBrush.Get(),
                                ring.points,
                                request->boundaryView,
                                request->key.z);
                        }

                        if (request->includeRoadDepictions) {
                            DrawWorkerRoadDepictionLines(
                                rt.Get(),
                                roadBrush.Get(),
                                roadCasingBrush.Get(),
                                request->boundaryView,
                                request->key.z,
                                request->roadRoutes,
                                request->hiddenRoadDepictionIds);
                        }

                        hr = rt->EndDraw();
                        if (SUCCEEDED(hr)) {
                            WICRect rect{};
                            rect.X = 0;
                            rect.Y = 0;
                            rect.Width = request->tileSize;
                            rect.Height = request->tileSize;

                            ComPtr<IWICBitmapLock> lock;
                            hr = wicBitmap->Lock(&rect, WICBitmapLockRead, &lock);
                            if (SUCCEEDED(hr) && lock) {
                                UINT stride = 0;
                                UINT dataSize = 0;
                                BYTE* data = nullptr;
                                hr = lock->GetStride(&stride);
                                if (SUCCEEDED(hr))
                                    hr = lock->GetDataPointer(&dataSize, &data);
                                if (SUCCEEDED(hr) && data && stride >= static_cast<UINT>(request->tileSize * 4)) {
                                    const size_t rowBytes = static_cast<size_t>(request->tileSize) * 4;
                                    result->pixels.resize(rowBytes * static_cast<size_t>(request->tileSize));
                                    for (int y = 0; y < request->tileSize; ++y) {
                                        std::memcpy(
                                            result->pixels.data() + rowBytes * static_cast<size_t>(y),
                                            data + static_cast<size_t>(stride) * static_cast<size_t>(y),
                                            rowBytes);
                                    }
                                    result->success = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        if (coInitialized)
            CoUninitialize();
        return result;
    }

    static std::unique_ptr<WeatherWarningTileBuildResult> RenderWeatherWarningTileOnWorker(
        std::unique_ptr<WeatherWarningTileBuildRequest> request)
    {
        auto result = std::make_unique<WeatherWarningTileBuildResult>();
        if (!request)
            return result;

        result->key = request->key;
        result->generation = request->generation;
        result->tileSize = request->tileSize;
        if (!request->warnings || request->warnings->empty())
            return result;

        const HRESULT coHr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        const bool coInitialized = SUCCEEDED(coHr);

        ComPtr<ID2D1Factory> factory;
        HRESULT hr = D2D1CreateFactory(D2D1_FACTORY_TYPE_SINGLE_THREADED, IID_PPV_ARGS(&factory));
        if (SUCCEEDED(hr)) {
            ComPtr<IWICImagingFactory> wicFactory;
            hr = CoCreateInstance(
                CLSID_WICImagingFactory,
                nullptr,
                CLSCTX_INPROC_SERVER,
                IID_PPV_ARGS(&wicFactory));
            if (SUCCEEDED(hr) && wicFactory) {
                ComPtr<IWICBitmap> wicBitmap;
                hr = wicFactory->CreateBitmap(
                    static_cast<UINT>(request->tileSize),
                    static_cast<UINT>(request->tileSize),
                    GUID_WICPixelFormat32bppPBGRA,
                    WICBitmapCacheOnLoad,
                    &wicBitmap);
                if (SUCCEEDED(hr) && wicBitmap) {
                    const D2D1_RENDER_TARGET_PROPERTIES props = D2D1::RenderTargetProperties(
                        D2D1_RENDER_TARGET_TYPE_DEFAULT,
                        D2D1::PixelFormat(
                            DXGI_FORMAT_B8G8R8A8_UNORM,
                            D2D1_ALPHA_MODE_PREMULTIPLIED),
                        96.0f,
                        96.0f);

                    ComPtr<ID2D1RenderTarget> rt;
                    hr = factory->CreateWicBitmapRenderTarget(wicBitmap.Get(), props, &rt);
                    if (SUCCEEDED(hr) && rt) {
                        std::array<ComPtr<ID2D1SolidColorBrush>, 3> fillBrushes;
                        std::array<ComPtr<ID2D1SolidColorBrush>, 3> strokeBrushes;
                        rt->CreateSolidColorBrush(
                            D2D1::ColorF(0.98f, 0.80f, 0.10f, 0.18f),
                            &fillBrushes[static_cast<size_t>(WeatherWarningColourClass::Yellow)]);
                        rt->CreateSolidColorBrush(
                            D2D1::ColorF(0.95f, 0.62f, 0.18f, 0.18f),
                            &fillBrushes[static_cast<size_t>(WeatherWarningColourClass::Amber)]);
                        rt->CreateSolidColorBrush(
                            D2D1::ColorF(0.85f, 0.10f, 0.10f, 0.17f),
                            &fillBrushes[static_cast<size_t>(WeatherWarningColourClass::Red)]);
                        rt->CreateSolidColorBrush(
                            D2D1::ColorF(0.98f, 0.80f, 0.10f, 0.96f),
                            &strokeBrushes[static_cast<size_t>(WeatherWarningColourClass::Yellow)]);
                        rt->CreateSolidColorBrush(
                            D2D1::ColorF(0.95f, 0.62f, 0.18f, 0.95f),
                            &strokeBrushes[static_cast<size_t>(WeatherWarningColourClass::Amber)]);
                        rt->CreateSolidColorBrush(
                            D2D1::ColorF(0.85f, 0.10f, 0.10f, 0.95f),
                            &strokeBrushes[static_cast<size_t>(WeatherWarningColourClass::Red)]);

                        rt->BeginDraw();
                        rt->SetTransform(D2D1::IdentityMatrix());
                        rt->Clear(D2D1::ColorF(0.0f, 0.0f, 0.0f, 0.0f));
                        for (const WeatherWarningTileSnapshot& warning : *request->warnings) {
                            if (warning.maxLat < request->view.minLat ||
                                warning.minLat > request->view.maxLat ||
                                (warning.maxLon - warning.minLon < 180.0 &&
                                 !LongitudeRangesIntersect(request->view, warning.minLon, warning.maxLon)))
                                continue;
                            const size_t colourIndex = static_cast<size_t>(warning.colour);
                            DrawWorkerWeatherWarningPolygon(
                                rt.Get(),
                                factory.Get(),
                                fillBrushes[colourIndex].Get(),
                                strokeBrushes[colourIndex].Get(),
                                warning.polygon,
                                request->view,
                                request->key.z);
                        }

                        hr = rt->EndDraw();
                        if (SUCCEEDED(hr)) {
                            WICRect rect{};
                            rect.Width = request->tileSize;
                            rect.Height = request->tileSize;
                            ComPtr<IWICBitmapLock> lock;
                            hr = wicBitmap->Lock(&rect, WICBitmapLockRead, &lock);
                            if (SUCCEEDED(hr) && lock) {
                                UINT stride = 0;
                                UINT dataSize = 0;
                                BYTE* data = nullptr;
                                hr = lock->GetStride(&stride);
                                if (SUCCEEDED(hr))
                                    hr = lock->GetDataPointer(&dataSize, &data);
                                if (SUCCEEDED(hr) && data &&
                                    stride >= static_cast<UINT>(request->tileSize * 4))
                                {
                                    const size_t rowBytes = static_cast<size_t>(request->tileSize) * 4;
                                    result->pixels.resize(rowBytes * static_cast<size_t>(request->tileSize));
                                    for (int y = 0; y < request->tileSize; ++y) {
                                        std::memcpy(
                                            result->pixels.data() + rowBytes * static_cast<size_t>(y),
                                            data + static_cast<size_t>(stride) * static_cast<size_t>(y),
                                            rowBytes);
                                    }
                                    result->success = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        if (coInitialized)
            CoUninitialize();
        return result;
    }

    std::unique_ptr<SceneCacheBuildRequest> BuildAsyncSceneCacheRequest(const ViewState& view)
    {
        auto request = std::make_unique<SceneCacheBuildRequest>();
        request->generation = m_sceneTileGeneration;
        request->colours = m_mapColours;
        request->zoom = m_zoom;
        request->cacheWidth = MaxValue(1, view.width + kSceneCachePanMarginPixels * 2);
        request->cacheHeight = MaxValue(1, view.height + kSceneCachePanMarginPixels * 2);
        request->viewportWidth = view.width;
        request->viewportHeight = view.height;
        request->displayWorldMap = m_displayWorldMap;
        request->includeRoadDepictions = !m_displayWorldMap && m_showRoadDepictions;
        request->roadRoutes = m_roadDepictionRoutes;
        request->hiddenRoadDepictionIds = m_normalizedHiddenRoadDepictionIds;

        const ViewState cacheView = BuildViewStateForSize(request->cacheWidth, request->cacheHeight);
        request->centerWorld = cacheView.centerWorld;
        request->boundaryView = BuildViewStateForSize(request->cacheWidth, request->cacheHeight, kBoundaryDrawMarginPixels);

        if (m_displayWorldMap) {
            request->rings.reserve(128);
            for (BoundaryRing& ring : m_worldBoundaryRings) {
                if (!RingIntersectsView(ring, request->boundaryView))
                    continue;

                BoundaryLod* lod = WorldBoundaryLodForZoom(ring, request->zoom);
                BoundaryRenderSource source = (lod && lod->points.size() >= 3)
                    ? MakeBoundaryRenderSource(*lod)
                    : MakeBoundaryRenderSource(ring);
                if (!BoundarySourceIntersectsView(source, request->boundaryView))
                    continue;

                const std::vector<GeoPoint>& points = (lod && lod->points.size() >= 3) ? lod->points : ring.points;
                if (points.size() >= 3)
                    request->rings.push_back({ points });
            }
        }
        else {
            request->rings.reserve(m_ukBoundaryRings.size());
            for (const BoundaryRing& ring : m_ukBoundaryRings) {
                if (ring.ireland && !m_showIreland)
                    continue;
                if (RingIntersectsView(ring, request->boundaryView) && ring.points.size() >= 3)
                    request->rings.push_back({ ring.points });
            }
        }

        return request;
    }

    std::vector<SceneTileDrawItem> BuildSceneTileDrawItems(const ViewState& view, int marginTiles) const
    {
        return BuildSceneTileDrawItemsForZoom(view, marginTiles, m_zoom);
    }

    std::vector<SceneTileDrawItem> BuildSceneTileDrawItemsForZoom(const ViewState& view, int marginTiles, int zoom) const
    {
        std::vector<SceneTileDrawItem> items;
        if (!HasSceneTileSources() || zoom < 0)
            return items;

        const double viewLeft = view.centerWorld.x - view.width * 0.5;
        const double viewRight = view.centerWorld.x + view.width * 0.5;
        const double viewTop = view.centerWorld.y - view.height * 0.5;
        const double viewBottom = view.centerWorld.y + view.height * 0.5;
        const int tileCount = SceneTileCountForZoom(zoom);
        const int xStart = static_cast<int>(std::floor(viewLeft / kSceneTileSize)) - marginTiles;
        const int xEnd = static_cast<int>(std::floor((viewRight - 0.001) / kSceneTileSize)) + marginTiles;
        const int yStart = ClampValue(static_cast<int>(std::floor(viewTop / kSceneTileSize)) - marginTiles, 0, tileCount - 1);
        const int yEnd = ClampValue(static_cast<int>(std::floor((viewBottom - 0.001) / kSceneTileSize)) + marginTiles, 0, tileCount - 1);

        const size_t reserveCount =
            static_cast<size_t>(MaxValue(0, xEnd - xStart + 1)) *
            static_cast<size_t>(MaxValue(0, yEnd - yStart + 1));
        items.reserve(reserveCount);

        for (int y = yStart; y <= yEnd; ++y) {
            for (int x = xStart; x <= xEnd; ++x) {
                SceneTileDrawItem item;
                item.drawTileX = x;
                item.drawTileY = y;
                item.key = SceneTileKey{
                    zoom,
                    NormalizeSceneTileX(x, zoom),
                    y,
                    m_displayWorldMap,
                    m_displayWorldMap || m_showIreland
                };
                item.dest = D2D1::RectF(
                    static_cast<float>(static_cast<double>(x) * kSceneTileSize - viewLeft),
                    static_cast<float>(static_cast<double>(y) * kSceneTileSize - viewTop),
                    static_cast<float>((static_cast<double>(x) + 1.0) * kSceneTileSize - viewLeft),
                    static_cast<float>((static_cast<double>(y) + 1.0) * kSceneTileSize - viewTop));
                items.push_back(item);
            }
        }

        return items;
    }

    bool HasSceneTileSources() const
    {
        if (m_displayWorldMap)
            return !m_worldBoundaryRings.empty();
        return !m_ukBoundaryRings.empty();
    }

    bool ShouldUseSceneTileCache() const
    {
        if (!HasSceneTileSources())
            return false;

        return true;
    }

    bool IsSceneTileCacheReady(const ViewState& view)
    {
        if (!ShouldUseSceneTileCache())
            return false;

        const std::vector<SceneTileDrawItem> items = BuildSceneTileDrawItems(view, 0);
        if (items.empty())
            return false;

        const ULONGLONG now = GetTickCount64();
        for (const SceneTileDrawItem& item : items) {
            auto it = m_sceneTiles.find(item.key);
            if (it == m_sceneTiles.end() || !it->second.bitmap)
                return false;
            it->second.lastUsedMs = now;
        }

        return true;
    }

    SceneTileEntry* FindReadySceneTile(const SceneTileKey& key)
    {
        auto it = m_sceneTiles.find(key);
        if (it == m_sceneTiles.end() || !it->second.bitmap)
            return nullptr;
        return &it->second;
    }

    bool HasFallbackSceneTile(const SceneTileKey& key)
    {
        if (key.z < kMaxZoom) {
            const int childZoom = key.z + 1;
            bool allChildrenReady = true;
            for (int childY = 0; childY < 2 && allChildrenReady; ++childY) {
                for (int childX = 0; childX < 2; ++childX) {
                    const SceneTileKey childKey{
                        childZoom,
                        NormalizeSceneTileX(key.x * 2 + childX, childZoom),
                        key.y * 2 + childY,
                        key.world,
                        key.irelandVisible
                    };
                    if (!FindReadySceneTile(childKey)) {
                        allChildrenReady = false;
                        break;
                    }
                }
            }
            if (allChildrenReady)
                return true;
        }

        if (key.z > kMinZoom) {
            const int parentZoom = key.z - 1;
            const SceneTileKey parentKey{
                parentZoom,
                NormalizeSceneTileX(key.x / 2, parentZoom),
                key.y / 2,
                key.world,
                key.irelandVisible
            };
            if (FindReadySceneTile(parentKey))
                return true;
        }

        return false;
    }

    bool DrawFallbackSceneTile(
        const SceneTileKey& key,
        const D2D1_RECT_F& destination,
        ULONGLONG useTime)
    {
        if (!m_rt)
            return false;

        if (key.z < kMaxZoom) {
            const int childZoom = key.z + 1;
            std::array<SceneTileEntry*, 4> children{};
            bool allChildrenReady = true;
            for (int childY = 0; childY < 2 && allChildrenReady; ++childY) {
                for (int childX = 0; childX < 2; ++childX) {
                    const SceneTileKey childKey{
                        childZoom,
                        NormalizeSceneTileX(key.x * 2 + childX, childZoom),
                        key.y * 2 + childY,
                        key.world,
                        key.irelandVisible
                    };
                    SceneTileEntry* child = FindReadySceneTile(childKey);
                    children[static_cast<size_t>(childY * 2 + childX)] = child;
                    if (!child) {
                        allChildrenReady = false;
                        break;
                    }
                }
            }

            if (allChildrenReady) {
                const float midX = (destination.left + destination.right) * 0.5f;
                const float midY = (destination.top + destination.bottom) * 0.5f;
                const D2D1_RECT_F childDestinations[] = {
                    D2D1::RectF(destination.left, destination.top, midX, midY),
                    D2D1::RectF(midX, destination.top, destination.right, midY),
                    D2D1::RectF(destination.left, midY, midX, destination.bottom),
                    D2D1::RectF(midX, midY, destination.right, destination.bottom)
                };
                for (size_t i = 0; i < children.size(); ++i) {
                    children[i]->lastUsedMs = useTime;
                    m_rt->DrawBitmap(
                        children[i]->bitmap.Get(),
                        childDestinations[i],
                        1.0f,
                        D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR);
                }
                return true;
            }
        }

        if (key.z <= kMinZoom)
            return false;

        const int parentZoom = key.z - 1;
        const SceneTileKey parentKey{
            parentZoom,
            NormalizeSceneTileX(key.x / 2, parentZoom),
            key.y / 2,
            key.world,
            key.irelandVisible
        };
        SceneTileEntry* parent = FindReadySceneTile(parentKey);
        if (!parent)
            return false;

        parent->lastUsedMs = useTime;
        const float sourceSize = static_cast<float>(kSceneTileSize) * 0.5f;
        const int sourceX = key.x & 1;
        const int sourceY = key.y & 1;
        const D2D1_RECT_F source = D2D1::RectF(
            sourceX * sourceSize,
            sourceY * sourceSize,
            (sourceX + 1) * sourceSize,
            (sourceY + 1) * sourceSize);
        m_rt->DrawBitmap(
            parent->bitmap.Get(),
            destination,
            1.0f,
            D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR,
            source);
        return true;
    }

    bool DrawSceneTileCache(
        const ViewState& view,
        bool requireComplete = true,
        bool* allReadyOut = nullptr,
        bool* anyDrawnOut = nullptr)
    {
        if (allReadyOut)
            *allReadyOut = false;
        if (anyDrawnOut)
            *anyDrawnOut = false;

        if (!m_rt || !ShouldUseSceneTileCache())
            return false;

        const std::vector<SceneTileDrawItem> items = BuildSceneTileDrawItems(view, 0);
        if (items.empty())
            return false;

        // Do not draw a partially-ready cache and then paint the live geography
        // over it. That double-composited individual tiles for one frame and was
        // the source of the brief dark/light flash while changing zoom levels.
        if (requireComplete) {
            for (const SceneTileDrawItem& item : items) {
                if (!FindReadySceneTile(item.key) && !HasFallbackSceneTile(item.key))
                    return false;
            }
        }

        const ULONGLONG now = GetTickCount64();
        bool allReady = true;
        bool anyDrawn = false;
        bool allCovered = true;
        for (const SceneTileDrawItem& item : items) {
            SceneTileEntry* entry = FindReadySceneTile(item.key);
            if (!entry) {
                allReady = false;
                if (DrawFallbackSceneTile(item.key, item.dest, now)) {
                    anyDrawn = true;
                    continue;
                }
                allCovered = false;
                continue;
            }

            entry->lastUsedMs = now;
            m_rt->DrawBitmap(
                entry->bitmap.Get(),
                item.dest,
                1.0f,
                D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR);
            anyDrawn = true;
        }

        if (allReadyOut)
            *allReadyOut = allReady;
        if (anyDrawnOut)
            *anyDrawnOut = anyDrawn;

        if (requireComplete)
            return allCovered && anyDrawn;
        return anyDrawn;
    }

    bool DrawWeatherWarningTileCache(const ViewState& view)
    {
        if (!m_rt || !CanUseWeatherWarningTileCache())
            return false;

        const std::vector<SceneTileDrawItem> items = BuildSceneTileDrawItems(view, 0);
        if (items.empty())
            return false;
        for (const SceneTileDrawItem& item : items) {
            auto it = m_weatherWarningTiles.find(item.key);
            if (it == m_weatherWarningTiles.end() || !it->second.bitmap)
                return false;
        }

        const ULONGLONG now = GetTickCount64();
        for (const SceneTileDrawItem& item : items) {
            SceneTileEntry& entry = m_weatherWarningTiles[item.key];
            entry.lastUsedMs = now;
            m_rt->DrawBitmap(
                entry.bitmap.Get(),
                item.dest,
                1.0f,
                D2D1_BITMAP_INTERPOLATION_MODE_LINEAR);
        }
        return true;
    }

    std::unique_ptr<WeatherWarningTileBuildRequest> BuildWeatherWarningTileRequest(
        const SceneTileKey& key)
    {
        if (!CanUseWeatherWarningTileCache())
            return nullptr;

        auto request = std::make_unique<WeatherWarningTileBuildRequest>();
        request->key = key;
        request->generation = m_weatherWarningTileGeneration;
        request->tileSize = kSceneTileSize;
        request->warnings = m_weatherWarningTileSnapshots;

        const double tileLeft = static_cast<double>(key.x) * kSceneTileSize;
        const double tileTop = static_cast<double>(key.y) * kSceneTileSize;
        request->tileCenterWorld = {
            tileLeft + kSceneTileSize * 0.5,
            tileTop + kSceneTileSize * 0.5
        };
        request->view = BuildViewStateFromCenter(
            kSceneTileSize,
            kSceneTileSize,
            key.z,
            request->tileCenterWorld,
            8.0);
        return request;
    }

    void QueueVisibleWeatherWarningTiles(const ViewState& view)
    {
        if (!CanUseWeatherWarningTileCache())
            return;

        std::vector<SceneTileDrawItem> items =
            BuildSceneTileDrawItems(view, kSceneTilePrefetchMarginTiles);
        if (items.empty())
            return;

        const D2D1_RECT_F viewport = D2D1::RectF(
            0.0f,
            0.0f,
            static_cast<float>(view.width),
            static_cast<float>(view.height));
        const float centerX = static_cast<float>(view.width) * 0.5f;
        const float centerY = static_cast<float>(view.height) * 0.5f;
        std::sort(items.begin(), items.end(), [viewport, centerX, centerY](const auto& a, const auto& b) {
            const float aArea = RectIntersectionArea(a.dest, viewport);
            const float bArea = RectIntersectionArea(b.dest, viewport);
            if (std::abs(aArea - bArea) > 0.5f)
                return aArea > bArea;
            return RectCenterDistanceSq(a.dest, centerX, centerY) <
                RectCenterDistanceSq(b.dest, centerX, centerY);
            });

        const ULONGLONG now = GetTickCount64();
        int requested = 0;
        std::unordered_set<SceneTileKey, SceneTileKeyHash> seen;
        for (const SceneTileDrawItem& item : items) {
            if (!seen.insert(item.key).second)
                continue;

            SceneTileEntry& entry = m_weatherWarningTiles[item.key];
            entry.lastUsedMs = now;
            if (entry.bitmap || entry.loading)
                continue;
            if (entry.failed && now < entry.lastAttemptMs + 2500)
                continue;
            if (m_weatherWarningTileBuildsInFlight >= kMaxWeatherWarningTileBuildsInFlight ||
                requested >= kMaxWeatherWarningTileRequestsPerPaint)
            {
                break;
            }

            auto request = BuildWeatherWarningTileRequest(item.key);
            if (!request)
                break;
            entry.loading = true;
            entry.failed = false;
            entry.lastAttemptMs = now;
            ++m_weatherWarningTileBuildsInFlight;
            ++requested;

            const HWND hwnd = m_hwnd;
            ScheduleMapTask([hwnd, request = std::move(request)]() mutable {
                auto result = RenderWeatherWarningTileOnWorker(std::move(request));
                WeatherWarningTileBuildResult* rawResult = result.release();
                if (!PostMessageW(
                    hwnd,
                    WM_APP_WEATHER_WARNING_TILE_READY,
                    0,
                    reinterpret_cast<LPARAM>(rawResult)))
                {
                    delete rawResult;
                }
                });
        }
    }

    void AdoptWeatherWarningTileResult(
        std::unique_ptr<WeatherWarningTileBuildResult> result)
    {
        if (!result || result->generation != m_weatherWarningTileGeneration)
            return;
        if (m_weatherWarningTileBuildsInFlight > 0)
            --m_weatherWarningTileBuildsInFlight;

        auto it = m_weatherWarningTiles.find(result->key);
        if (it == m_weatherWarningTiles.end())
            it = m_weatherWarningTiles.emplace(result->key, SceneTileEntry{}).first;
        SceneTileEntry& entry = it->second;
        entry.loading = false;
        entry.lastUsedMs = GetTickCount64();

        if (!result->success || result->pixels.empty()) {
            entry.failed = true;
            entry.lastAttemptMs = GetTickCount64();
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        EnsureDeviceResources();
        if (!m_rt)
            return;
        const D2D1_BITMAP_PROPERTIES props = D2D1::BitmapProperties(
            D2D1::PixelFormat(
                DXGI_FORMAT_B8G8R8A8_UNORM,
                D2D1_ALPHA_MODE_PREMULTIPLIED),
            96.0f,
            96.0f);
        ComPtr<ID2D1Bitmap> bitmap;
        const HRESULT hr = m_rt->CreateBitmap(
            D2D1::SizeU(
                static_cast<UINT32>(result->tileSize),
                static_cast<UINT32>(result->tileSize)),
            result->pixels.data(),
            static_cast<UINT32>(result->tileSize * 4),
            props,
            &bitmap);
        if (FAILED(hr) || !bitmap) {
            entry.failed = true;
            entry.lastAttemptMs = GetTickCount64();
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        entry.bitmap = std::move(bitmap);
        entry.failed = false;
        PruneWeatherWarningTileCache();
        InvalidateRect(m_hwnd, nullptr, FALSE);
    }

    void PruneWeatherWarningTileCache()
    {
        if (m_weatherWarningTiles.size() <= kMaxWeatherWarningTileCacheEntries)
            return;

        std::vector<std::pair<SceneTileKey, ULONGLONG>> candidates;
        candidates.reserve(m_weatherWarningTiles.size());
        for (const auto& [key, entry] : m_weatherWarningTiles) {
            if (!entry.loading)
                candidates.push_back({ key, entry.lastUsedMs });
        }
        std::sort(candidates.begin(), candidates.end(), [](const auto& a, const auto& b) {
            return a.second < b.second;
            });

        size_t toRemove = m_weatherWarningTiles.size() - kMaxWeatherWarningTileCacheEntries;
        for (const auto& candidate : candidates) {
            if (toRemove == 0)
                break;
            m_weatherWarningTiles.erase(candidate.first);
            --toRemove;
        }
    }

    void ClearWeatherWarningTileCache()
    {
        ++m_weatherWarningTileGeneration;
        m_weatherWarningTiles.clear();
        m_weatherWarningTileBuildsInFlight = 0;
    }

    std::unique_ptr<SceneTileBuildRequest> BuildSceneTileRequest(const SceneTileKey& key)
    {
        auto request = std::make_unique<SceneTileBuildRequest>();
        request->key = key;
        request->generation = m_sceneTileGeneration;
        request->colours = m_mapColours;
        request->tileSize = kSceneTileSize;
        request->includeRoadDepictions = !key.world && m_showRoadDepictions;
        request->roadRoutes = m_roadDepictionRoutes;
        request->hiddenRoadDepictionIds = m_normalizedHiddenRoadDepictionIds;

        const double tileLeft = static_cast<double>(key.x) * kSceneTileSize;
        const double tileTop = static_cast<double>(key.y) * kSceneTileSize;
        request->tileCenterWorld = {
            tileLeft + kSceneTileSize * 0.5,
            tileTop + kSceneTileSize * 0.5
        };
        request->boundaryView = BuildViewStateFromCenter(
            kSceneTileSize,
            kSceneTileSize,
            key.z,
            request->tileCenterWorld,
            64.0);

        request->rings.reserve(16);
        if (key.world) {
            for (BoundaryRing& ring : m_worldBoundaryRings) {
                if (!RingIntersectsView(ring, request->boundaryView))
                    continue;

                BoundaryLod* lod = WorldBoundaryLodForZoom(ring, key.z);
                BoundaryRenderSource source = (lod && lod->points.size() >= 3)
                    ? MakeBoundaryRenderSource(*lod)
                    : MakeBoundaryRenderSource(ring);
                if (!BoundarySourceIntersectsView(source, request->boundaryView))
                    continue;

                const std::vector<GeoPoint>& points = (lod && lod->points.size() >= 3) ? lod->points : ring.points;
                if (points.size() >= 3)
                    request->rings.push_back({ points });
            }
        }
        else {
            for (const BoundaryRing& ring : m_ukBoundaryRings) {
                if (ring.ireland && !key.irelandVisible)
                    continue;
                if (RingIntersectsView(ring, request->boundaryView) && ring.points.size() >= 3)
                    request->rings.push_back({ ring.points });
            }
        }

        return request;
    }

    void QueueVisibleSceneTiles(const ViewState& view)
    {
        if (!ShouldUseSceneTileCache() || m_sceneTileBuildsInFlight >= kMaxSceneTileBuildsInFlight)
            return;

        std::vector<SceneTileDrawItem> items = BuildSceneTileDrawItems(view, kSceneTilePrefetchMarginTiles);
        if (items.empty())
            return;

        const D2D1_RECT_F viewport = D2D1::RectF(
            0.0f,
            0.0f,
            static_cast<float>(view.width),
            static_cast<float>(view.height));
        const float centerX = static_cast<float>(view.width) * 0.5f;
        const float centerY = static_cast<float>(view.height) * 0.5f;
        std::sort(items.begin(), items.end(), [viewport, centerX, centerY](const auto& a, const auto& b) {
            const float aArea = RectIntersectionArea(a.dest, viewport);
            const float bArea = RectIntersectionArea(b.dest, viewport);
            if (std::abs(aArea - bArea) > 0.5f)
                return aArea > bArea;

            return RectCenterDistanceSq(a.dest, centerX, centerY) <
                RectCenterDistanceSq(b.dest, centerX, centerY);
            });

        // A settled view already has the parent pixels needed to zoom in. To
        // zoom out, it needs land and roads beyond the current viewport. Warm
        // that wider view only after the current/nearby tile requests.
        if (!m_interactivePan && !IsOverlayUiDragActive() && m_zoom > kMinZoom) {
            const int widerZoom = m_zoom - 1;
            // Cursor-anchored zoom-out can shift the new centre by a quarter
            // of the viewport in either direction, e.g. at the window edge.
            const auto widerView = BuildViewStateFromCenter(
                view.width + (view.width + 1) / 2, view.height + (view.height + 1) / 2, widerZoom,
                { view.centerWorld.x * 0.5, view.centerWorld.y * 0.5 });
            auto widerItems = BuildSceneTileDrawItemsForZoom(widerView, 0, widerZoom);
            const float widerCenterX = widerView.width * 0.5f;
            const float widerCenterY = widerView.height * 0.5f;
            std::sort(widerItems.begin(), widerItems.end(), [=](const auto& a, const auto& b) {
                return RectCenterDistanceSq(a.dest, widerCenterX, widerCenterY) <
                    RectCenterDistanceSq(b.dest, widerCenterX, widerCenterY);
            });
            items.insert(items.end(), widerItems.begin(), widerItems.end());
        }

        const ULONGLONG now = GetTickCount64();
        int requested = 0;
        std::unordered_set<SceneTileKey, SceneTileKeyHash> seen;
        for (const SceneTileDrawItem& item : items) {
            if (!seen.insert(item.key).second)
                continue;

            SceneTileEntry& entry = m_sceneTiles[item.key];
            entry.lastUsedMs = now;
            if (entry.bitmap || entry.loading)
                continue;
            if (entry.failed && now < entry.lastAttemptMs + 2500)
                continue;
            if (m_sceneTileBuildsInFlight >= kMaxSceneTileBuildsInFlight ||
                requested >= kMaxSceneTileRequestsPerPaint)
            {
                break;
            }

            auto request = BuildSceneTileRequest(item.key);
            entry.loading = true;
            entry.failed = false;
            entry.lastAttemptMs = now;
            ++m_sceneTileBuildsInFlight;
            ++requested;

            HWND hwnd = m_hwnd;
            ScheduleMapTask([hwnd, request = std::move(request)]() mutable {
                auto result = RenderSceneTileOnWorker(std::move(request));
                SceneTileBuildResult* rawResult = result.release();
                if (!PostMessageW(hwnd, WM_APP_SCENE_TILE_READY, 0, reinterpret_cast<LPARAM>(rawResult)))
                    delete rawResult;
                });
        }
    }

    void AdoptSceneTileResult(std::unique_ptr<SceneTileBuildResult> result)
    {
        if (!result || result->generation != m_sceneTileGeneration)
            return;

        if (m_sceneTileBuildsInFlight > 0)
            --m_sceneTileBuildsInFlight;

        auto it = m_sceneTiles.find(result->key);
        if (it == m_sceneTiles.end())
            it = m_sceneTiles.emplace(result->key, SceneTileEntry{}).first;

        it->second.loading = false;
        it->second.lastUsedMs = GetTickCount64();

        if (!result->success || result->pixels.empty()) {
            it->second.failed = true;
            it->second.lastAttemptMs = GetTickCount64();
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        EnsureDeviceResources();
        if (!m_rt)
            return;

        D2D1_BITMAP_PROPERTIES props = D2D1::BitmapProperties(
            D2D1::PixelFormat(DXGI_FORMAT_B8G8R8A8_UNORM, D2D1_ALPHA_MODE_PREMULTIPLIED),
            96.0f,
            96.0f);
        ComPtr<ID2D1Bitmap> bitmap;
        HRESULT hr = m_rt->CreateBitmap(
            D2D1::SizeU(static_cast<UINT32>(result->tileSize), static_cast<UINT32>(result->tileSize)),
            result->pixels.data(),
            static_cast<UINT32>(result->tileSize * 4),
            props,
            &bitmap);
        if (FAILED(hr) || !bitmap) {
            it->second.failed = true;
            it->second.lastAttemptMs = GetTickCount64();
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        it->second.bitmap = bitmap;
        it->second.failed = false;
        PruneSceneTileCache();
        InvalidateRect(m_hwnd, nullptr, FALSE);
    }

    void PruneSceneTileCache()
    {
        if (m_sceneTiles.size() <= kMaxSceneTileCacheEntries)
            return;

        std::vector<std::pair<SceneTileKey, ULONGLONG>> candidates;
        candidates.reserve(m_sceneTiles.size());
        for (const auto& [key, entry] : m_sceneTiles) {
            if (!entry.loading)
                candidates.push_back({ key, entry.lastUsedMs });
        }

        std::sort(candidates.begin(), candidates.end(), [](const auto& a, const auto& b) {
            return a.second < b.second;
            });

        size_t toRemove = m_sceneTiles.size() - kMaxSceneTileCacheEntries;
        for (const auto& candidate : candidates) {
            if (toRemove == 0)
                break;
            m_sceneTiles.erase(candidate.first);
            --toRemove;
        }
    }

    void ClearSceneTileCache()
    {
        ++m_sceneTileGeneration;
        m_sceneTiles.clear();
        m_sceneTileBuildsInFlight = 0;
    }

    bool QueueSceneCacheRebuild(const ViewState& view)
    {
        if (m_sceneCacheBuildInFlight)
            return true;

        auto request = BuildAsyncSceneCacheRequest(view);
        if (!request)
            return false;

        m_sceneCacheBuildInFlight = true;
        HWND hwnd = m_hwnd;
        ScheduleMapTask([hwnd, request = std::move(request)]() mutable {
            auto result = RenderSceneCacheOnWorker(std::move(request));
            SceneCacheBuildResult* rawResult = result.release();
            if (!PostMessageW(hwnd, WM_APP_SCENE_CACHE_READY, 0, reinterpret_cast<LPARAM>(rawResult)))
                delete rawResult;
            });
        return true;
    }

    void AdoptAsyncSceneCacheResult(std::unique_ptr<SceneCacheBuildResult> result)
    {
        m_sceneCacheBuildInFlight = false;
        if (!result || result->generation != m_sceneTileGeneration || !result->success || result->pixels.empty()) {
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        EnsureDeviceResources();
        if (!m_rt)
            return;

        const ViewState view = BuildViewState();
        if (result->viewportWidth != view.width ||
            result->viewportHeight != view.height ||
            result->zoom != m_zoom ||
            result->displayWorldMap != m_displayWorldMap ||
            !SceneCacheResultCoversView(*result, view))
        {
            m_sceneCacheDirty = true;
            QueueSceneCacheRebuild(view);
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        D2D1_BITMAP_PROPERTIES props = D2D1::BitmapProperties(
            D2D1::PixelFormat(DXGI_FORMAT_B8G8R8A8_UNORM, D2D1_ALPHA_MODE_PREMULTIPLIED),
            96.0f,
            96.0f);
        ComPtr<ID2D1Bitmap> bitmap;
        HRESULT hr = m_rt->CreateBitmap(
            D2D1::SizeU(static_cast<UINT32>(result->cacheWidth), static_cast<UINT32>(result->cacheHeight)),
            result->pixels.data(),
            static_cast<UINT32>(result->cacheWidth * 4),
            props,
            &bitmap);
        if (FAILED(hr) || !bitmap) {
            InvalidateRect(m_hwnd, nullptr, FALSE);
            return;
        }

        m_sceneBitmap = bitmap;
        m_sceneBitmapBack.Reset();
        m_sceneBitmapWidth = result->cacheWidth;
        m_sceneBitmapHeight = result->cacheHeight;
        m_sceneViewportWidth = result->viewportWidth;
        m_sceneViewportHeight = result->viewportHeight;
        m_sceneCacheDirty = false;
        m_sceneCacheRefreshPending = false;
        m_sceneCacheAllowDirtyUntilMs = 0;
        m_sceneCacheLastRebuildMs = GetTickCount64();
        KillTimer(m_hwnd, kSceneCacheRefreshTimer);
        m_sceneBitmapZoom = result->zoom;
        m_sceneBitmapCenterWorld = result->centerWorld;
        InvalidateRect(m_hwnd, nullptr, FALSE);
    }

    bool RebuildSceneCache(const ViewState& view)
    {
        if (!m_rt)
            return false;

        const int cacheW = MaxValue(1, view.width + kSceneCachePanMarginPixels * 2);
        const int cacheH = MaxValue(1, view.height + kSceneCachePanMarginPixels * 2);

        ComPtr<ID2D1BitmapRenderTarget> cacheTarget;
        D2D1_SIZE_F desiredSize = D2D1::SizeF(static_cast<float>(cacheW), static_cast<float>(cacheH));
        D2D1_SIZE_U desiredPixels = D2D1::SizeU(static_cast<UINT32>(cacheW), static_cast<UINT32>(cacheH));
        D2D1_PIXEL_FORMAT pixelFormat = D2D1::PixelFormat(
            DXGI_FORMAT_B8G8R8A8_UNORM,
            D2D1_ALPHA_MODE_PREMULTIPLIED);
        HRESULT hr = m_rt->CreateCompatibleRenderTarget(
            &desiredSize,
            &desiredPixels,
            &pixelFormat,
            D2D1_COMPATIBLE_RENDER_TARGET_OPTIONS_NONE,
            &cacheTarget);
        if (FAILED(hr) || !cacheTarget)
            return false;

        ComPtr<ID2D1RenderTarget> previousTarget = m_rt;
        ComPtr<ID2D1RenderTarget> cacheRenderTarget;
        cacheTarget.As(&cacheRenderTarget);
        m_rt = cacheRenderTarget;

        const ViewState cacheView = BuildViewStateForSize(cacheW, cacheH);
        const ViewState cacheOverlayView = BuildViewStateForSize(cacheW, cacheH, 220.0);
        const ViewState cacheBoundaryView = BuildViewStateForSize(cacheW, cacheH, kBoundaryDrawMarginPixels);

        m_rt->BeginDraw();
        m_rt->SetTransform(D2D1::Matrix3x2F::Identity());
        m_rt->Clear(D2D1::ColorF(0.0f, 0.0f, 0.0f, 0.0f));
        DrawMapGeographyBase(cacheOverlayView, cacheBoundaryView);
        hr = m_rt->EndDraw();

        ComPtr<ID2D1Bitmap> bitmap;
        if (SUCCEEDED(hr))
            hr = cacheTarget->GetBitmap(&bitmap);

        m_rt = previousTarget;

        if (FAILED(hr) || !bitmap) {
            InvalidateSceneCache();
            return false;
        }

        m_sceneBitmap = bitmap;
        m_sceneBitmapBack.Reset();
        m_sceneBitmapWidth = cacheW;
        m_sceneBitmapHeight = cacheH;
        m_sceneViewportWidth = view.width;
        m_sceneViewportHeight = view.height;
        m_sceneCacheDirty = false;
        m_sceneCacheRefreshPending = false;
        m_sceneCacheAllowDirtyUntilMs = 0;
        m_sceneCacheLastRebuildMs = GetTickCount64();
        KillTimer(m_hwnd, kSceneCacheRefreshTimer);
        m_sceneBitmapZoom = m_zoom;
        m_sceneBitmapCenterWorld = cacheView.centerWorld;
        return true;
    }

    bool IsSceneCacheCurrent(const ViewState& view, bool allowDirty = false, bool allowScaled = false) const
    {
        if (!m_rt || !m_sceneBitmap || m_sceneBitmapWidth <= 0 || m_sceneBitmapHeight <= 0)
            return false;
        if (m_sceneCacheDirty && !allowDirty)
            return false;

        D2D1_RECT_F dest{};
        double scale = 1.0;
        return GetSceneCachePlacement(view, allowScaled, dest, scale) && SceneCacheCoversView(view, dest);
    }

    bool IsOverlayUiDragActive() const
    {
        return m_notificationUiMouseDown ||
            m_allIncidentsPointerDown ||
            m_roadDepictionsPointerDown ||
            m_draggingToolbarPanel ||
            m_draggingCountdownPanel ||
            m_draggingUsersPanel ||
            m_draggingPrivateChatPanel ||
            m_draggingResponderChatPanel ||
            m_draggingFpsCounter ||
            m_draggingCommsIndicator ||
            m_draggingRoadIncidentPanel ||
            m_draggingRoadIncidentPanelScrollbar ||
            m_draggingRoadIncidentDetailsScrollbar ||
            m_draggingNotificationHistoryPanel ||
            m_draggingNotificationHistoryScrollbar ||
            m_draggingNotificationHistoryContent;
    }

    bool DrawCachedScene(const ViewState& view, bool allowScaled, D2D1_RECT_F* destOut = nullptr, bool requireFullCoverage = true)
    {
        if (!m_rt || !m_sceneBitmap || m_sceneBitmapWidth <= 0 || m_sceneBitmapHeight <= 0)
            return false;

        D2D1_RECT_F dest{};
        double scale = 1.0;
        if (!GetSceneCachePlacement(view, allowScaled, dest, scale))
            return false;
        if (requireFullCoverage && !SceneCacheCoversView(view, dest))
            return false;

        const D2D1_RECT_F viewport = D2D1::RectF(
            0.0f,
            0.0f,
            static_cast<float>(view.width),
            static_cast<float>(view.height));
        const D2D1_RECT_F drawDest = D2D1::RectF(
            MaxValue(viewport.left, dest.left),
            MaxValue(viewport.top, dest.top),
            MinValue(viewport.right, dest.right),
            MinValue(viewport.bottom, dest.bottom));
        if (drawDest.right <= drawDest.left || drawDest.bottom <= drawDest.top)
            return false;

        const D2D1_RECT_F sourceRect = D2D1::RectF(
            ClampValue(static_cast<float>((drawDest.left - dest.left) / scale), 0.0f, static_cast<float>(m_sceneBitmapWidth)),
            ClampValue(static_cast<float>((drawDest.top - dest.top) / scale), 0.0f, static_cast<float>(m_sceneBitmapHeight)),
            ClampValue(static_cast<float>((drawDest.right - dest.left) / scale), 0.0f, static_cast<float>(m_sceneBitmapWidth)),
            ClampValue(static_cast<float>((drawDest.bottom - dest.top) / scale), 0.0f, static_cast<float>(m_sceneBitmapHeight)));
        if (sourceRect.right <= sourceRect.left || sourceRect.bottom <= sourceRect.top)
            return false;

        const D2D1_BITMAP_INTERPOLATION_MODE interpolation =
            (m_zoom == m_sceneBitmapZoom)
            ? D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR
            : D2D1_BITMAP_INTERPOLATION_MODE_NEAREST_NEIGHBOR;
        m_rt->DrawBitmap(
            m_sceneBitmap.Get(),
            drawDest,
            1.0f,
            interpolation,
            sourceRect);
        if (destOut)
            *destOut = dest;
        return true;
    }

    void DrawMapGeographyBase(const ViewState& overlayView, const ViewState& boundaryView)
    {
        if (!m_displayWorldMap) {
            DrawUkBoundary(boundaryView);
            DrawRoadDepictionLines(overlayView);
        }
        else
            DrawWorldBoundary(boundaryView);
    }

    void DrawMapStaticLabels(const ViewState& overlayView, std::vector<D2D1_RECT_F>& occupiedLabelRects)
    {
        if (m_displayWorldMap)
            return;

        DrawRoadDepictionLabels(overlayView, occupiedLabelRects);
        DrawCityAnchors(overlayView, occupiedLabelRects);
    }

    void DrawWorldBoundaryPreview(const ViewState& view)
    {
        if (m_worldBoundaryRings.empty()) {
            DrawWorldBaseMap(view);
            return;
        }

        struct VisibleWorldPreviewRing
        {
            BoundaryRing* ring = nullptr;
            BoundaryLod* lod = nullptr;
        };

        std::vector<VisibleWorldPreviewRing> visibleRings;
        std::vector<BoundaryRenderSource> visibleSources;
        visibleRings.reserve(64);
        visibleSources.reserve(64);

        for (BoundaryRing& ring : m_worldBoundaryRings) {
            if (!RingIntersectsView(ring, view))
                continue;

            BoundaryLod* lod = WorldBoundaryLodForZoom(ring, m_zoom);
            BoundaryRenderSource source = (lod && lod->points.size() >= 3)
                ? MakeBoundaryRenderSource(*lod)
                : MakeBoundaryRenderSource(ring);
            if (!BoundarySourceIntersectsView(source, view))
                continue;

            visibleSources.push_back(source);
            visibleRings.push_back({ &ring, lod });
        }

        DrawHighZoomBoundaryFill(view, visibleSources);

        for (VisibleWorldPreviewRing& item : visibleRings) {
            if (item.lod && item.lod->points.size() >= 3)
                DrawBoundaryRingVisibleStroke(*item.lod, view);
            else if (item.ring)
                DrawBoundaryRingVisibleStroke(*item.ring, view);
        }
    }

    void DrawMapGeographyPreview(const ViewState& overlayView, const ViewState& boundaryView)
    {
        if (!m_displayWorldMap) {
            DrawUkBoundary(boundaryView);
            DrawRoadDepictionLines(overlayView);
            return;
        }

        DrawWorldBoundaryPreview(boundaryView);
    }

    void DrawSceneBase(
        const ViewState& tileView,
        const ViewState& overlayView,
        const ViewState& boundaryView,
        bool interactive = false,
        bool requestMissingTiles = true)
    {
        DrawTilesForView(tileView, interactive, nullptr, requestMissingTiles);
        DrawMapGeographyBase(overlayView, boundaryView);
    }

    void DrawDynamicSceneOverlays(const ViewState& overlayView, const std::vector<D2D1_RECT_F>& occupiedLabels = {})
    {
        double stageStartMs = MapPerformanceTimeMs();
        const bool drewWeatherWarningTiles = DrawWeatherWarningTileCache(overlayView);
        TraceSlowPaintStage(L"OverlayWeatherWarningTiles", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawWeatherWarningPolygonsAndExclusionHatches(
            overlayView,
            drewWeatherWarningTiles);
        TraceSlowPaintStage(L"OverlayWeatherWarningPolygons", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawNotificationPolygons(overlayView);
        TraceSlowPaintStage(L"OverlayNotificationPolygons", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawEarthquakes(overlayView);
        TraceSlowPaintStage(L"OverlayEarthquakes", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawWeatherSystems(overlayView);
        TraceSlowPaintStage(L"OverlayWeatherSystems", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawWeatherWarningMarkers(overlayView, occupiedLabels);
        TraceSlowPaintStage(L"OverlayWeatherWarningMarkers", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawFloods(overlayView);
        TraceSlowPaintStage(L"OverlayFloods", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawNotes(overlayView);
        TraceSlowPaintStage(L"OverlayNotes", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        stageStartMs = MapPerformanceTimeMs();
        DrawMarkers(overlayView);
        TraceSlowPaintStage(L"OverlayMarkers", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        DrawHoveredWeatherForecast(overlayView);
    }

    std::vector<D2D1_RECT_F> BuildExposedSceneStrips(const ViewState& view, const D2D1_RECT_F& cachedDest) const
    {
        const float width = static_cast<float>(view.width);
        const float height = static_cast<float>(view.height);
        const float left = ClampValue(cachedDest.left, 0.0f, width);
        const float top = ClampValue(cachedDest.top, 0.0f, height);
        const float right = ClampValue(cachedDest.right, 0.0f, width);
        const float bottom = ClampValue(cachedDest.bottom, 0.0f, height);

        std::vector<D2D1_RECT_F> strips;
        strips.reserve(4);

        auto addStrip = [&strips](const D2D1_RECT_F& strip) {
            if (strip.right > strip.left && strip.bottom > strip.top)
                strips.push_back(strip);
            };

        addStrip(D2D1::RectF(0.0f, 0.0f, left, height));
        addStrip(D2D1::RectF(right, 0.0f, width, height));
        addStrip(D2D1::RectF(left, 0.0f, right, top));
        addStrip(D2D1::RectF(left, bottom, right, height));

        return strips;
    }

    void DrawTilesInClip(const D2D1_RECT_F& clip)
    {
        if (!m_rt || clip.right <= clip.left || clip.bottom <= clip.top)
            return;

        m_rt->PushAxisAlignedClip(clip, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        DrawTiles(true, &clip);
        m_rt->PopAxisAlignedClip();
    }

    void DrawExposedCachedSceneTiles(const std::vector<D2D1_RECT_F>& strips)
    {
        for (const D2D1_RECT_F& strip : strips)
            DrawTilesInClip(strip);
    }

    void DrawSceneOverlaysInClip(const D2D1_RECT_F& clip, const ViewState& overlayView, const ViewState& boundaryView)
    {
        if (!m_rt || clip.right <= clip.left || clip.bottom <= clip.top)
            return;

        const bool hadClip = m_hasOverlayClip;
        const D2D1_RECT_F previousClip = m_overlayClip;
        m_hasOverlayClip = true;
        m_overlayClip = clip;

        m_rt->PushAxisAlignedClip(clip, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        DrawDynamicSceneOverlays(overlayView);
        m_rt->PopAxisAlignedClip();

        m_hasOverlayClip = hadClip;
        m_overlayClip = previousClip;
    }

    void DrawExposedCachedSceneEdges(const std::vector<D2D1_RECT_F>& strips, const ViewState& overlayView, const ViewState& boundaryView)
    {
        // The cached scene is only the previous viewport. Draw full overlays just
        // into newly exposed strips so panning reveals boundary/fill/markers ahead
        // of the cursor without paying to redraw the whole map each frame.
        for (const D2D1_RECT_F& strip : strips)
            DrawSceneOverlaysInClip(strip, overlayView, boundaryView);
    }

    void DrawOverlayPanel(OverlayPanelKind panel, const ViewState& view)
    {
        m_drawingOverlayPanel = panel;
        switch (panel) {
        case OverlayPanelKind::MapControls: DrawMapControls(); break;
        case OverlayPanelKind::Countdown: DrawCountdownPanel(view); break;
        case OverlayPanelKind::RoadIncidents: DrawRoadIncidentPanel(view); break;
        case OverlayPanelKind::AllIncidents: DrawAllIncidents(view); break;
        case OverlayPanelKind::RoadDepictions: DrawRoadDepictionsOverlay(view); break;
        case OverlayPanelKind::Notification: DrawNotificationInterface(view); break;
        case OverlayPanelKind::Users: DrawUsersPanel(view); break;
        case OverlayPanelKind::PrivateChat: DrawPrivateChat(view); break;
        case OverlayPanelKind::ResponderChat: DrawResponderChat(view); break;
        case OverlayPanelKind::Comms: DrawCommsIndicator(view); break;
        case OverlayPanelKind::Fps: DrawFpsCounter(); break;
        case OverlayPanelKind::NoteEditor: DrawNoteEditor(view); break;
        case OverlayPanelKind::None: break;
        }
        m_drawingOverlayPanel = OverlayPanelKind::None;
    }

    void DrawOverlayPanels(const ViewState& view)
    {
        for (OverlayPanelKind panel : m_overlayPanelOrder)
            DrawOverlayPanel(panel, view);
    }

    void OnPaint()
    {
        PAINTSTRUCT ps{};
        BeginPaint(m_hwnd, &ps);

        const double paintStartMs = MapPerformanceTimeMs();
        double stageStartMs = paintStartMs;
        EnsureDeviceResources();
        TraceSlowPaintStage(L"EnsureDeviceResources", MapPerformanceTimeMs() - stageStartMs, m_interactivePan);
        if (m_rt) {
            const bool interactive = m_interactivePan;
            const bool deferTileBuilds = interactive && m_wheelZoomActive;
            m_interactiveTileRequestsThisFrame = 0;
            const ViewState view = BuildViewState();
            const ViewState overlayView = BuildViewState(220.0);
            const ViewState boundaryView = BuildViewState(kBoundaryDrawMarginPixels);
            bool drewCachedScene = false;
            D2D1_RECT_F cachedSceneDest{};
            const bool allowStaleSceneForOverlayDrag = IsOverlayUiDragActive();
            const bool allowDeferredDirtyScene =
                m_sceneCacheDirty &&
                m_sceneCacheAllowDirtyUntilMs != 0 &&
                GetTickCount64() < m_sceneCacheAllowDirtyUntilMs;
            const bool allowDirtyScene = interactive || allowStaleSceneForOverlayDrag || allowDeferredDirtyScene;
            const bool allowScaledScene = false;
            const bool useSceneTileCache = ShouldUseSceneTileCache();
            // The fixed world-coordinate tile cache supersedes the older giant
            // viewport cache whenever boundary data is available. Building both
            // in parallel consumed a full extra CPU core and tens of megabytes on
            // every zoom even though the viewport bitmap could never be selected.
            const bool useViewportSceneCache = !m_displayWorldMap && !useSceneTileCache;
            const bool cacheCurrent =
                useViewportSceneCache &&
                IsSceneCacheCurrent(view, allowDirtyScene, allowScaledScene);
            stageStartMs = MapPerformanceTimeMs();
            // A wheel burst can pass through several scales before a tile
            // finishes. Keep drawing from cache/preview, then build the scale
            // the user actually stops on. Drag-panning continues to prefetch.
            if (useSceneTileCache && !deferTileBuilds)
                QueueVisibleSceneTiles(view);
            TraceSlowPaintStage(L"QueueVisibleSceneTiles", MapPerformanceTimeMs() - stageStartMs, interactive);
            stageStartMs = MapPerformanceTimeMs();
            if (!deferTileBuilds)
                QueueVisibleWeatherWarningTiles(view);
            TraceSlowPaintStage(L"QueueWeatherWarningTiles", MapPerformanceTimeMs() - stageStartMs, interactive);
            bool sceneTileCacheReady = false;
            bool drawPreviewWhileCacheBuilds = false;

            if (useViewportSceneCache && !interactive && !cacheCurrent) {
                stageStartMs = MapPerformanceTimeMs();
                QueueSceneCacheRebuild(view);
                TraceSlowPaintStage(L"QueueSceneCacheRebuild", MapPerformanceTimeMs() - stageStartMs, interactive);
            }

            stageStartMs = MapPerformanceTimeMs();
            m_rt->BeginDraw();
            m_rt->Clear(m_mapColours.water.D2DColour());
            TraceSlowPaintStage(L"BeginDrawClear", MapPerformanceTimeMs() - stageStartMs, interactive);
            m_tileBitmapDecodesThisFrame = 0;
            m_pendingTileBitmapDecode = false;
            stageStartMs = MapPerformanceTimeMs();
            DrawTiles(interactive);
            TraceSlowPaintStage(L"DrawTiles", MapPerformanceTimeMs() - stageStartMs, interactive);

            stageStartMs = MapPerformanceTimeMs();
            if (useSceneTileCache) {
                bool anySceneTileDrawn = false;
                const bool requireCompleteSceneTiles = true;
                drewCachedScene = DrawSceneTileCache(
                    view,
                    requireCompleteSceneTiles,
                    &sceneTileCacheReady,
                    &anySceneTileDrawn);

                if (m_displayWorldMap && !drewCachedScene)
                    drawPreviewWhileCacheBuilds = true;
            }
            else if (useViewportSceneCache && IsSceneCacheCurrent(view, allowDirtyScene, allowScaledScene)) {
                drewCachedScene = DrawCachedScene(view, allowScaledScene, &cachedSceneDest);
            }
            else if (useViewportSceneCache && m_sceneBitmap && m_zoom == m_sceneBitmapZoom) {
                drewCachedScene = DrawCachedScene(view, allowScaledScene, &cachedSceneDest, false);
            }
            TraceSlowPaintStage(L"DrawCachedScene", MapPerformanceTimeMs() - stageStartMs, interactive);

            if (!drewCachedScene || drawPreviewWhileCacheBuilds) {
                stageStartMs = MapPerformanceTimeMs();
                if (drawPreviewWhileCacheBuilds)
                    DrawMapGeographyPreview(overlayView, boundaryView);
                else
                    DrawMapGeographyBase(overlayView, boundaryView);
                TraceSlowPaintStage(L"DrawMapGeography", MapPerformanceTimeMs() - stageStartMs, interactive);
            }
            stageStartMs = MapPerformanceTimeMs();
            const auto radar = DrawWeatherRadar(view, interactive);
            std::vector<D2D1_RECT_F> occupiedLabelRects;
            DrawMapStaticLabels(overlayView, occupiedLabelRects);
            TraceSlowPaintStage(L"DrawMapStaticLabels", MapPerformanceTimeMs() - stageStartMs, interactive);
            stageStartMs = MapPerformanceTimeMs();
            DrawDynamicSceneOverlays(overlayView, occupiedLabelRects);
            TraceSlowPaintStage(L"DrawDynamicSceneOverlays", MapPerformanceTimeMs() - stageStartMs, interactive);

            stageStartMs = MapPerformanceTimeMs();
            DrawMapChrome();
            DrawWeatherRadarStatus(view, radar);
            DrawAlertOverlay(overlayView);
            UpdateFpsSample();
            DrawOverlayPanels(view);
            DrawOverlayContextMenus();
            TraceSlowPaintStage(L"DrawMapUi", MapPerformanceTimeMs() - stageStartMs, interactive);

            stageStartMs = MapPerformanceTimeMs();
            HRESULT hr = m_rt->EndDraw();
            TraceSlowPaintStage(L"EndDraw", MapPerformanceTimeMs() - stageStartMs, interactive);
            if (hr == D2DERR_RECREATE_TARGET)
                DiscardDeviceResources();
            else if (m_pendingTileBitmapDecode && !interactive)
                InvalidateRect(m_hwnd, nullptr, FALSE);

            TraceSlowPaintStage(L"TotalPaint", MapPerformanceTimeMs() - paintStartMs, interactive);
        }

        EndPaint(m_hwnd, &ps);
    }

    void DrawClosedPolygon(const GeoPoint* pts, size_t count)
    {
        if (!m_rt || !g_d2dFactory || !pts || count < 3)
            return;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(g_d2dFactory->CreatePathGeometry(&geom)))
            return;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return;

        sink->BeginFigure(GeoToScreen(pts[0].lat, pts[0].lon), D2D1_FIGURE_BEGIN_FILLED);

        for (size_t i = 1; i < count; ++i) {
            sink->AddLine(GeoToScreen(pts[i].lat, pts[i].lon));
        }

        sink->EndFigure(D2D1_FIGURE_END_CLOSED);

        if (FAILED(sink->Close()))
            return;

        if (m_outlineFillBrush)
            m_rt->FillGeometry(geom.Get(), m_outlineFillBrush.Get());

        if (m_outlineStrokeBrush)
            m_rt->DrawGeometry(geom.Get(), m_outlineStrokeBrush.Get(), 2.0f);
    }

    void DrawUkOutline()
    {
        static const GeoPoint greatBritain[] = {
            { 50.05, -5.75 }, { 50.30, -5.30 }, { 50.48, -4.90 }, { 50.65, -4.20 },
            { 50.83, -3.50 }, { 51.05, -2.90 }, { 51.30, -2.40 }, { 51.55, -2.00 },
            { 51.85, -1.65 }, { 52.20, -1.20 }, { 52.55, -0.95 }, { 52.90, -0.90 },
            { 53.25, -1.00 }, { 53.65, -1.35 }, { 54.00, -1.85 }, { 54.35, -2.50 },
            { 54.60, -3.10 }, { 54.95, -3.60 }, { 55.30, -4.10 }, { 55.65, -4.65 },
            { 55.95, -5.10 }, { 56.20, -5.05 }, { 56.35, -4.60 }, { 56.45, -4.00 },
            { 56.40, -3.30 }, { 56.30, -2.60 }, { 56.10, -1.90 }, { 55.90, -1.30 },
            { 55.70, -0.65 }, { 55.45, -0.15 }, { 55.05,  0.10 }, { 54.65,  0.25 },
            { 54.20,  0.30 }, { 53.75,  0.24 }, { 53.30,  0.15 }, { 52.85,  0.15 },
            { 52.35,  0.05 }, { 51.95, -0.15 }, { 51.50, -0.40 }, { 51.10, -0.70 },
            { 50.80, -1.05 }, { 50.50, -1.45 }, { 50.28, -1.95 }, { 50.12, -2.60 },
            { 50.05, -3.40 }, { 50.02, -4.40 }, { 50.05, -5.20 }
        };

        static const GeoPoint northernIreland[] = {
            { 54.00, -8.15 }, { 54.25, -8.00 }, { 54.55, -7.70 }, { 54.85, -7.30 },
            { 55.10, -6.90 }, { 55.25, -6.40 }, { 55.20, -6.00 }, { 54.95, -5.90 },
            { 54.60, -6.05 }, { 54.25, -6.45 }, { 54.05, -6.95 }, { 54.00, -7.50 },
            { 54.00, -8.15 }
        };

        DrawClosedPolygon(greatBritain, _countof(greatBritain));
        DrawClosedPolygon(northernIreland, _countof(northernIreland));
    }

    void DrawWorldPolygon(const ViewState& view, const GeoPoint* pts, size_t count)
    {
        if (!m_rt || !g_d2dFactory || !pts || count < 3)
            return;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(g_d2dFactory->CreatePathGeometry(&geom)))
            return;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return;

        sink->BeginFigure(GeoToScreen(view, pts[0].lat, pts[0].lon), D2D1_FIGURE_BEGIN_FILLED);
        for (size_t i = 1; i < count; ++i)
            sink->AddLine(GeoToScreen(view, pts[i].lat, pts[i].lon));
        sink->EndFigure(D2D1_FIGURE_END_CLOSED);

        if (FAILED(sink->Close()))
            return;

        if (m_outlineFillBrush)
            m_rt->FillGeometry(geom.Get(), m_outlineFillBrush.Get());
        if (m_outlineStrokeBrush)
            m_rt->DrawGeometry(geom.Get(), m_outlineStrokeBrush.Get(), 1.5f);
    }

    void DrawWorldBaseMap(const ViewState& view)
    {
        static const GeoPoint northAmerica[] = {
            { 71.0, -168.0 }, { 72.0, -135.0 }, { 64.0, -90.0 }, { 58.0, -58.0 },
            { 47.0, -52.0 }, { 31.0, -82.0 }, { 15.0, -83.0 }, { 8.0, -79.0 },
            { 15.0, -103.0 }, { 32.0, -124.0 }, { 49.0, -126.0 }, { 58.0, -150.0 }
        };
        static const GeoPoint southAmerica[] = {
            { 13.0, -81.0 }, { 10.0, -61.0 }, { -5.0, -43.0 }, { -21.0, -39.0 },
            { -35.0, -53.0 }, { -55.0, -69.0 }, { -37.0, -73.0 }, { -18.0, -76.0 },
            { 2.0, -79.0 }
        };
        static const GeoPoint greenland[] = {
            { 83.0, -73.0 }, { 82.0, -18.0 }, { 72.0, -12.0 }, { 59.0, -43.0 },
            { 63.0, -58.0 }, { 73.0, -62.0 }
        };
        static const GeoPoint eurasia[] = {
            { 72.0, -10.0 }, { 70.0, 35.0 }, { 74.0, 95.0 }, { 67.0, 160.0 },
            { 52.0, 178.0 }, { 34.0, 140.0 }, { 22.0, 106.0 }, { 6.0, 95.0 },
            { 9.0, 77.0 }, { 29.0, 67.0 }, { 13.0, 45.0 }, { 30.0, 33.0 },
            { 37.0, 15.0 }, { 42.0, -8.0 }, { 56.0, -11.0 }
        };
        static const GeoPoint africa[] = {
            { 36.0, -17.0 }, { 32.0, 35.0 }, { 12.0, 50.0 }, { -11.0, 42.0 },
            { -35.0, 20.0 }, { -30.0, 16.0 }, { -7.0, 9.0 }, { 7.0, -14.0 }
        };
        static const GeoPoint australia[] = {
            { -11.0, 113.0 }, { -12.0, 153.0 }, { -28.0, 154.0 }, { -39.0, 145.0 },
            { -35.0, 115.0 }, { -22.0, 112.0 }
        };
        static const GeoPoint antarctica[] = {
            { -62.0, -180.0 }, { -66.0, -120.0 }, { -70.0, -45.0 }, { -68.0, 35.0 },
            { -66.0, 115.0 }, { -63.0, 180.0 }, { -82.0, 180.0 }, { -82.0, -180.0 }
        };

        DrawWorldPolygon(view, northAmerica, _countof(northAmerica));
        DrawWorldPolygon(view, southAmerica, _countof(southAmerica));
        DrawWorldPolygon(view, greenland, _countof(greenland));
        DrawWorldPolygon(view, eurasia, _countof(eurasia));
        DrawWorldPolygon(view, africa, _countof(africa));
        DrawWorldPolygon(view, australia, _countof(australia));
        DrawWorldPolygon(view, antarctica, _countof(antarctica));
    }

    static bool LongitudeRangesIntersect(const ViewState& view, double minLon, double maxLon)
    {
        if (view.allLongitudes)
            return true;

        minLon = NormalizeLongitude(minLon);
        maxLon = NormalizeLongitude(maxLon);

        if (view.wrapsLongitude)
            return maxLon >= view.minLon || minLon <= view.maxLon;

        return maxLon >= view.minLon && minLon <= view.maxLon;
    }

    static bool RingIntersectsView(const BoundaryRing& ring, const ViewState& view)
    {
        if (ring.points.size() < 3)
            return false;

        if (ring.maxLat < view.minLat || ring.minLat > view.maxLat)
            return false;

        return LongitudeRangesIntersect(view, ring.minLon, ring.maxLon);
    }

    template <typename BoundaryLike>
    static BoundaryRenderSource MakeBoundaryRenderSource(const BoundaryLike& ring)
    {
        return BoundaryRenderSource{
            &ring.segmentsByMinLat,
            ring.minLat,
            ring.maxLat,
            ring.minLon,
            ring.maxLon
        };
    }

    static bool BoundarySourceIntersectsView(const BoundaryRenderSource& source, const ViewState& view)
    {
        if (!source.segments || source.segments->empty())
            return false;

        if (source.maxLat < view.minLat || source.minLat > view.maxLat)
            return false;

        return LongitudeRangesIntersect(view, source.minLon, source.maxLon);
    }

    void DrawHighZoomBoundaryFill(const ViewState& view, const std::vector<BoundaryRenderSource>& sources)
    {
        if (!m_rt || !m_outlineFillBrush || sources.empty())
            return;

        // At close zoom levels, filling the whole viewport when the centre is on
        // land paints nearby sea green. Instead, fill scanline spans inside the
        // visible boundary. Respect clipped edge renders too, so panning can draw
        // newly exposed strips without reprocessing or repainting the whole map.
        const float clipLeft = m_hasOverlayClip ? ClampValue(m_overlayClip.left, 0.0f, static_cast<float>(view.width)) : 0.0f;
        const float clipRight = m_hasOverlayClip ? ClampValue(m_overlayClip.right, 0.0f, static_cast<float>(view.width)) : static_cast<float>(view.width);
        const int yStart = m_hasOverlayClip ? ClampValue(static_cast<int>(std::floor(m_overlayClip.top)), 0, view.height) : 0;
        const int yEnd = m_hasOverlayClip ? ClampValue(static_cast<int>(std::ceil(m_overlayClip.bottom)), 0, view.height) : view.height;
        if (clipRight <= clipLeft || yEnd <= yStart)
            return;

        const auto latitudeAtRow = [&](int y) {
            const double worldY = view.centerWorld.y + (y + 0.5 - view.height * 0.5);
            return WorldToGeo(view.centerWorld.x, worldY, m_zoom).lat;
        };
        const double south = latitudeAtRow(yEnd - 1);
        const double north = latitudeAtRow(yStart);
        struct RingSweep
        {
            const std::vector<BoundarySegment>* segments = nullptr;
            size_t next = 0;
            std::vector<const BoundarySegment*> active;
        };
        std::vector<RingSweep> rings;
        rings.reserve(sources.size());
        for (const auto& source : sources) {
            if (source.segments && !source.segments->empty() && source.maxLat > south && source.minLat <= north)
                rings.push_back({ source.segments });
        }
        if (rings.empty())
            return;

        const double worldSize = WorldPixelSizeForZoom(m_zoom);
        const double halfWorld = worldSize * 0.5;
        std::vector<float> intersections;
        intersections.reserve(16);
        std::vector<std::pair<float, float>> spans;
        std::vector<std::pair<float, float>> runSpans;
        int runBottom = yEnd;
        const auto drawRun = [&](int top) {
            for (const auto& span : runSpans) {
                m_rt->FillRectangle(
                    D2D1::RectF(span.first, static_cast<float>(top), span.second, static_cast<float>(runBottom)),
                    m_outlineFillBrush.Get());
            }
        };

        // Latitude increases from the bottom of the screen. Enter each sorted
        // edge once and only revisit edges that still cross the next row.
        for (int y = yEnd - 1; y >= yStart; --y) {
            const double lat = latitudeAtRow(y);
            intersections.clear();
            const auto addCrossing = [&](const BoundarySegment& segment) {
                const double t = (lat - segment.a.lat) / (segment.b.lat - segment.a.lat);
                const double lon = segment.a.lon + (segment.b.lon - segment.a.lon) * t;
                double x = (lon + 180.0) / 360.0 * worldSize - view.centerWorld.x;
                while (x > halfWorld)
                    x -= worldSize;
                while (x < -halfWorld)
                    x += worldSize;
                intersections.push_back(static_cast<float>(x + view.width * 0.5));
            };
            for (auto& ring : rings) {
                size_t kept = 0;
                for (const BoundarySegment* segment : ring.active) {
                    if (segment->maxLat > lat) {
                        addCrossing(*segment);
                        ring.active[kept++] = segment;
                    }
                }
                ring.active.resize(kept);
                const auto& segments = *ring.segments;
                while (ring.next < segments.size() && segments[ring.next].minLat <= lat) {
                    const auto& segment = segments[ring.next++];
                    if (segment.maxLat > lat && std::abs(segment.b.lat - segment.a.lat) >= 1e-12) {
                        addCrossing(segment);
                        ring.active.push_back(&segment);
                    }
                }
            }

            std::sort(intersections.begin(), intersections.end());
            spans.clear();
            for (size_t i = 0; i + 1 < intersections.size(); i += 2) {
                const float left = MaxValue(intersections[i], clipLeft);
                const float right = MinValue(intersections[i + 1], clipRight);
                if (right > left)
                    spans.emplace_back(left, right);
            }
            // In fully inland views hundreds of rows have the same span.
            if (spans != runSpans) {
                drawRun(y + 1);
                runSpans.swap(spans);
                runBottom = y + 1;
            }
        }
        drawRun(yStart);
    }

    static BoundaryLod* WorldBoundaryLodForZoom(BoundaryRing& ring, int zoom)
    {
        if (ring.worldLods.size() < 4)
            return nullptr;
        if (zoom <= 3)
            return &ring.worldLods[3];
        if (zoom <= 5)
            return &ring.worldLods[2];
        if (zoom <= 9)
            return &ring.worldLods[1];
        return &ring.worldLods[0];
    }

    template <typename BoundaryLike>
    bool EnsureBoundaryFillGeometry(BoundaryLike& ring)
    {
        if (!g_d2dFactory || ring.points.size() < 3)
            return false;
        if (ring.fillGeometry)
            return true;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(g_d2dFactory->CreatePathGeometry(&geom)))
            return false;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return false;

        sink->SetFillMode(D2D1_FILL_MODE_ALTERNATE);

        constexpr double baseWorldSize = 256.0;
        constexpr double halfBaseWorld = baseWorldSize * 0.5;

        WorldPoint first = GeoToWorld(ring.points[0].lat, ring.points[0].lon, 0);
        double previousX = first.x;
        ring.geometryMinX = ring.geometryMaxX = first.x;
        ring.geometryMinY = ring.geometryMaxY = first.y;
        sink->BeginFigure(D2D1::Point2F(static_cast<float>(first.x), static_cast<float>(first.y)), D2D1_FIGURE_BEGIN_FILLED);

        const bool hasExplicitClose = ring.points.size() > 1 && SameGeoPoint(ring.points.front(), ring.points.back());
        const size_t pointCount = ring.points.size();

        for (size_t i = 1; i < pointCount; ++i) {
            WorldPoint p = GeoToWorld(ring.points[i].lat, ring.points[i].lon, 0);
            while (p.x - previousX > halfBaseWorld)
                p.x -= baseWorldSize;
            while (p.x - previousX < -halfBaseWorld)
                p.x += baseWorldSize;
            previousX = p.x;
            ring.geometryMinX = MinValue(ring.geometryMinX, p.x);
            ring.geometryMaxX = MaxValue(ring.geometryMaxX, p.x);
            ring.geometryMinY = MinValue(ring.geometryMinY, p.y);
            ring.geometryMaxY = MaxValue(ring.geometryMaxY, p.y);
            sink->AddLine(D2D1::Point2F(static_cast<float>(p.x), static_cast<float>(p.y)));
        }

        sink->EndFigure(hasExplicitClose ? D2D1_FIGURE_END_OPEN : D2D1_FIGURE_END_CLOSED);

        if (FAILED(sink->Close()))
            return false;

        ring.fillGeometry = geom;
        ring.fillGeometryZoom = 0;
        return true;
    }

    template <typename BoundaryLike>
    void DrawBoundaryRingFull(BoundaryLike& ring, const ViewState& view)
    {
        if (!m_rt || !EnsureBoundaryFillGeometry(ring))
            return;

        const double scale = static_cast<double>(1 << m_zoom);
        const double worldSize = 256.0 * scale;
        const double viewLeft = view.centerWorld.x - view.width * 0.5;
        const double viewRight = view.centerWorld.x + view.width * 0.5;
        const double viewTop = view.centerWorld.y - view.height * 0.5;
        const double viewBottom = view.centerWorld.y + view.height * 0.5;
        const double geomTop = ring.geometryMinY * scale;
        const double geomBottom = ring.geometryMaxY * scale;
        if (geomBottom < viewTop - 4.0 || geomTop > viewBottom + 4.0)
            return;

        D2D1_MATRIX_3X2_F oldTransform{};
        m_rt->GetTransform(&oldTransform);

        const int minCopy = static_cast<int>(std::floor((viewLeft - ring.geometryMaxX * scale) / worldSize)) - 1;
        const int maxCopy = static_cast<int>(std::ceil((viewRight - ring.geometryMinX * scale) / worldSize)) + 1;
        for (int copy = minCopy; copy <= maxCopy; ++copy) {
            const double shiftX = static_cast<double>(copy) * worldSize;
            const double geomLeft = ring.geometryMinX * scale + shiftX;
            const double geomRight = ring.geometryMaxX * scale + shiftX;
            if (geomRight < viewLeft - 4.0 || geomLeft > viewRight + 4.0)
                continue;

            const double dx = -view.centerWorld.x + view.width * 0.5 + shiftX;
            const double dy = -view.centerWorld.y + view.height * 0.5;
            const D2D1_MATRIX_3X2_F transform = D2D1::Matrix3x2F(
                static_cast<float>(scale), 0.0f,
                0.0f, static_cast<float>(scale),
                static_cast<float>(dx), static_cast<float>(dy));
            m_rt->SetTransform(transform);

            if (m_outlineFillBrush)
                m_rt->FillGeometry(ring.fillGeometry.Get(), m_outlineFillBrush.Get());

            if (m_outlineStrokeBrush) {
                const float strokeWidth = static_cast<float>(2.0 / MaxValue(scale, 1.0));
                m_rt->DrawGeometry(ring.fillGeometry.Get(), m_outlineStrokeBrush.Get(), strokeWidth);
            }
        }

        m_rt->SetTransform(oldTransform);
    }

    template <typename BoundaryLike>
    void DrawBoundaryRingVisibleStroke(const BoundaryLike& ring, const ViewState& view)
    {
        if (!m_rt || !m_outlineStrokeBrush || ring.segmentsByMinLat.empty())
            return;

        ComPtr<ID2D1PathGeometry> geom;
        if (FAILED(g_d2dFactory->CreatePathGeometry(&geom)))
            return;

        ComPtr<ID2D1GeometrySink> sink;
        if (FAILED(geom->Open(&sink)))
            return;

        bool hasFigure = false;
        for (const BoundarySegment& segment : ring.segmentsByMinLat) {
            if (segment.minLat > view.maxLat)
                break;
            if (segment.maxLat < view.minLat)
                continue;

            if (!LongitudeRangesIntersect(view, segment.minLon, segment.maxLon))
                continue;

            const double worldSize = 256.0 * static_cast<double>(1 << m_zoom);
            const double halfWorld = worldSize * 0.5;
            WorldPoint worldA = GeoToWorld(segment.a.lat, segment.a.lon, m_zoom);
            WorldPoint worldB = GeoToWorld(segment.b.lat, segment.b.lon, m_zoom);
            while (worldA.x - view.centerWorld.x > halfWorld)
                worldA.x -= worldSize;
            while (worldA.x - view.centerWorld.x < -halfWorld)
                worldA.x += worldSize;
            while (worldB.x - worldA.x > halfWorld)
                worldB.x -= worldSize;
            while (worldB.x - worldA.x < -halfWorld)
                worldB.x += worldSize;

            const D2D1_POINT_2F a = D2D1::Point2F(
                static_cast<float>((worldA.x - view.centerWorld.x) + view.width * 0.5),
                static_cast<float>((worldA.y - view.centerWorld.y) + view.height * 0.5));
            const D2D1_POINT_2F b = D2D1::Point2F(
                static_cast<float>((worldB.x - view.centerWorld.x) + view.width * 0.5),
                static_cast<float>((worldB.y - view.centerWorld.y) + view.height * 0.5));
            if (m_hasOverlayClip) {
                D2D1_RECT_F segmentRect = D2D1::RectF(
                    MinValue(a.x, b.x) - 2.0f,
                    MinValue(a.y, b.y) - 2.0f,
                    MaxValue(a.x, b.x) + 2.0f,
                    MaxValue(a.y, b.y) + 2.0f);
                if (!RectsIntersect(segmentRect, m_overlayClip))
                    continue;
            }

            sink->BeginFigure(a, D2D1_FIGURE_BEGIN_HOLLOW);
            sink->AddLine(b);
            sink->EndFigure(D2D1_FIGURE_END_OPEN);
            hasFigure = true;
        }

        HRESULT closeHr = sink->Close();
        if (FAILED(closeHr) || !hasFigure)
            return;

        m_rt->DrawGeometry(geom.Get(), m_outlineStrokeBrush.Get(), 2.0f);
    }

    void DrawUkBoundary(const ViewState& view)
    {
        if (m_ukBoundaryRings.empty())
            return;

        // Full detailed polygon fills are best for broad overview zooms, but become
        // expensive at the mid/detail zoom where coastline complexity is crowded.
        // From that point on, use the clipped scanline fill plus visible stroke
        // path; it preserves the same land/sea result while avoiding full-ring
        // geometry rebuilds during pan and repaint.
        const bool fullBoundary = !m_hasOverlayClip && !m_interactivePan && m_zoom <= kFullBoundaryMaxZoom;

        std::vector<BoundaryRenderSource> visibleSources;
        if (!fullBoundary)
            visibleSources.reserve(m_ukBoundaryRings.size());

        for (const BoundaryRing& ring : m_ukBoundaryRings) {
            if (ring.ireland && !m_showIreland)
                continue;
            if (RingIntersectsView(ring, view))
                visibleSources.push_back(MakeBoundaryRenderSource(ring));
        }

        if (!fullBoundary) {
            // At close zoom levels the fill renderer is already clipped to the
            // actual visible boundary spans. Run it whenever a high-zoom boundary
            // is visible rather than gating on the viewport centre; otherwise
            // panning over coastline can randomly drop all land tint as soon as
            // the centre point crosses water.
            DrawHighZoomBoundaryFill(view, visibleSources);
        }

        for (auto& ring : m_ukBoundaryRings) {
            if (ring.ireland && !m_showIreland)
                continue;
            if (!RingIntersectsView(ring, view))
                continue;

            if (fullBoundary)
                DrawBoundaryRingFull(ring, view);
            else
                DrawBoundaryRingVisibleStroke(ring, view);
        }
    }

    void DrawWorldBoundary(const ViewState& view)
    {
        if (m_worldBoundaryRings.empty()) {
            DrawWorldBaseMap(view);
            return;
        }

        struct VisibleWorldRing
        {
            BoundaryRing* ring = nullptr;
            BoundaryLod* lod = nullptr;
        };
        const bool broadWorldView = m_zoom <= kWorldCachedGeographyMaxZoom;
        const bool fillBoundary =
            !m_hasOverlayClip &&
            (broadWorldView || (!m_interactivePan && m_zoom <= kWorldGeometryFillMaxZoom));
        std::vector<VisibleWorldRing> visibleRings;
        std::vector<BoundaryRenderSource> visibleSources;
        visibleRings.reserve(64);
        visibleSources.reserve(64);

        for (BoundaryRing& ring : m_worldBoundaryRings) {
            if (!RingIntersectsView(ring, view))
                continue;

            BoundaryLod* lod = WorldBoundaryLodForZoom(ring, m_zoom);
            BoundaryRenderSource source = (lod && lod->points.size() >= 3)
                ? MakeBoundaryRenderSource(*lod)
                : MakeBoundaryRenderSource(ring);
            if (!BoundarySourceIntersectsView(source, view))
                continue;

            visibleRings.push_back({ &ring, lod });
            visibleSources.push_back(source);
        }

        if (!fillBoundary)
            DrawHighZoomBoundaryFill(view, visibleSources);

        for (VisibleWorldRing& item : visibleRings) {
            if (item.lod && item.lod->points.size() >= 3) {
                if (fillBoundary)
                    DrawBoundaryRingFull(*item.lod, view);
                else
                    DrawBoundaryRingVisibleStroke(*item.lod, view);
            }
            else if (item.ring) {
                if (fillBoundary)
                    DrawBoundaryRingFull(*item.ring, view);
                else
                    DrawBoundaryRingVisibleStroke(*item.ring, view);
            }
        }
    }

    HWND m_hwnd = nullptr;
    std::vector<TrafficAlert> m_alerts;
    std::vector<MapNote> m_notes;
    std::vector<ChatMessage> m_chatMessages;
    std::vector<PrivateMessage> m_privateMessages;
    std::vector<OnlineUser> m_onlineUsers;
    bool m_onlineUsersStale = false;
    std::unordered_map<std::wstring, size_t> m_privateMessageUnreadCounts;
    std::vector<GeoPolygon> m_notificationPolygons;
    std::vector<GeoPoint> m_draftPolygon;
    std::vector<EarthquakeEvent> m_earthquakes;
    std::vector<WeatherSystemEvent> m_weatherSystems;
    std::vector<WeatherWarningEvent> m_weatherWarnings;
    std::vector<FloodEvent> m_floods;
    std::wstring m_selectedId;
    SelectCallback m_onSelect;
    EventSelectCallback m_onEventSelect;
    IncidentDeselectCallback m_onIncidentDeselect;
    EventActionCallback m_onEventAction;
    NoteCreateCallback m_onNoteCreate;
    NoteUpdateCallback m_onNoteUpdate;
    NoteDeleteCallback m_onNoteDelete;
    PolygonPointCallback m_onPolygonPoint;
    PolygonPointMoveCallback m_onPolygonPointMove;
    PolygonPointDeleteCallback m_onPolygonPointDelete;
    PolygonClearCallback m_onPolygonClear;
    NotificationHistoryClearCallback m_onNotificationHistoryClear;
    NotificationHistoryActivateCallback m_onNotificationHistoryActivate;
    NotificationHistoryDeleteCallback m_onNotificationHistoryDelete;
    NotificationHistoryActionCallback m_onNotificationHistoryAction;
    ChatSendCallback m_onChatSend;
    PrivateChatSendCallback m_onPrivateChatSend;
    PrivateChatStateCallback m_onPrivateChatState;
    CountdownPresetsChangedCallback m_onCountdownPresetsChanged;
    ChatClearCallback m_onChatClear;
    ChatMessageActionCallback m_onChatMessageAction;
    UserActionCallback m_onUserAction;
    PanelCloseCallback m_onPanelClose;
    MapDisplayModeCallback m_onMapDisplayMode;
    IrelandVisibilityCallback m_onIrelandVisibility;
    OverlayPositionsChangedCallback m_onOverlayPositionsChanged;
    RoadIncidentFilterCallback m_onRoadIncidentFilter;
    AllIncidentsSelectCallback m_onAllIncidentsSelect;
    AllIncidentsRefreshCallback m_onAllIncidentsRefresh;
    AllIncidentsReadChangedCallback m_onAllIncidentsReadChanged;
    RoadDepictionsCallback m_onRoadDepictions;

    int m_zoom = kDefaultZoom;
    double m_centerLat = kDefaultCenterLat;
    double m_centerLon = kDefaultCenterLon;

    POINT m_mouseDown{};
    POINT m_lastMouse{};
    POINT m_hoverPoint{ -10000, -10000 };
    bool m_dragging = false;
    bool m_interactivePan = false;
    bool m_wheelZoomActive = false;
    bool m_notificationUiMouseDown = false;
    bool m_leftButtonDown = false;
    bool m_polygonCaptureActive = false;
    bool m_draggingPolygonPoint = false;
    size_t m_activeNotificationPolygonIndex = static_cast<size_t>(-1);
    size_t m_draggingPolygonIndex = static_cast<size_t>(-1);
    size_t m_draggingPolygonPointIndex = static_cast<size_t>(-1);
    bool m_trackingMouseLeave = false;
    int m_interactiveTileRequestsThisFrame = 0;
    std::wstring m_hoveredAlertId;
    std::wstring m_hoveredEarthquakeId;
    std::wstring m_hoveredWeatherSystemId;
    std::optional<WeatherForecastHit> m_hoveredWeatherForecast;
    WeatherWarningHit m_hoveredWeatherWarning;
    std::optional<GeoPoint> m_selectedWeatherWarningAnchor;
    std::wstring m_hoveredFloodId;
    NoteEditorMode m_noteEditorMode = NoteEditorMode::None;
    size_t m_noteEditorIndex = static_cast<size_t>(-1);
    std::wstring m_noteEditorText;
    size_t m_noteEditorCursor = 0;
    double m_noteEditorLat = 0.0;
    double m_noteEditorLon = 0.0;
    OverlayInputFocus m_overlayInputFocus = OverlayInputFocus::None;
    std::vector<OverlayPanelKind> m_overlayPanelOrder{
        OverlayPanelKind::MapControls,
        OverlayPanelKind::Countdown,
        OverlayPanelKind::RoadIncidents,
        OverlayPanelKind::AllIncidents,
        OverlayPanelKind::RoadDepictions,
        OverlayPanelKind::Notification,
        OverlayPanelKind::Users,
        OverlayPanelKind::PrivateChat,
        OverlayPanelKind::ResponderChat,
        OverlayPanelKind::Comms,
        OverlayPanelKind::Fps,
        OverlayPanelKind::NoteEditor
    };
    OverlayPanelKind m_drawingOverlayPanel = OverlayPanelKind::None;
    AllIncidentsOverlay m_allIncidents;
    bool m_allIncidentsPointerDown = false;
    RoadDepictionsOverlay m_roadDepictions;
    bool m_roadDepictionsPointerDown = false;
    AppNotification m_activeNotification;
    std::vector<AppNotification> m_notificationHistory;
    bool m_hasActiveNotification = false;
    bool m_activeNotificationClosing = false;
    float m_activeNotificationProgress = 0.0f;
    map_overlay_animation::Transition m_activeNotificationTransition;
    bool m_showNotificationHistory = false;
    bool m_notificationHistoryCollapsed = false;
    float m_notificationHistoryOpenProgress = 0.0f;
    map_overlay_animation::Transition m_notificationHistoryTransition;
    bool m_showEarthquakeOverlayLabels = false;
    bool m_showIncidentOverlayLabels = false;
    bool m_showNotificationPolygons = true;
    bool m_showWeatherSystemOverlayLabels = false;
    bool m_showWeatherRadar = false;
    bool m_radarCatalogFailed = false;
    int64_t m_latestRadarTime = 0;
    int64_t m_displayedRadarTime = 0;
    std::shared_ptr<RadarCatalogRequest> m_radarCatalogRequest;
    bool m_showWeatherWarningOverlayLabels = false;
    bool m_showWeatherWarningPolygons = true;
    bool m_showFloodOverlayLabels = false;
    bool m_showAreaLabels = true;
    bool m_showRoadDepictions = false;
    std::shared_ptr<const std::vector<RoadDepictionRoute>> m_roadDepictionRoutes =
        std::make_shared<std::vector<RoadDepictionRoute>>(BuiltInRoadDepictionRoutes());
    std::unordered_set<std::wstring> m_hiddenRoadDepictionIds;
    std::unordered_set<std::wstring> m_normalizedHiddenRoadDepictionIds;
    bool m_displayWorldMap = false;
    bool m_showIreland = true;
    bool m_showFpsCounter = false;
    bool m_showToolbarPanel = true;
    bool m_showCountdownPanel = false;
    bool m_showCommsIndicator = true;
    bool m_showRoadIncidentPanel = true;
    bool m_roadIncidentPanelCollapsed = false;
    float m_roadIncidentPanelOpenProgress = 1.0f;
    map_overlay_animation::Transition m_roadIncidentPanelTransition;
    bool m_avoidOverlaysForNotifications = true;
    bool m_countdownRunning = false;
    bool m_countdownStarted = false;
    bool m_countdownCompleted = false;
    map_overlay_animation::Attention m_countdownAttention;
    bool m_countdownWarningPlayed = false;
    bool m_countdownInputValid = true;
    bool m_countdownReplaceOnType = false;
    int m_countdownEditingPreset = -1;
    bool m_draggingCountdownPanel = false;
    std::wstring m_countdownDurationText = L"05:00";
    std::wstring m_countdownEditOriginalText = L"05:00";
    std::array<std::wstring, 3> m_countdownPresets{ L"05:00", L"10:00", L"15:00" };
    ULONGLONG m_countdownRemainingMs = 5ULL * 60ULL * 1000ULL;
    ULONGLONG m_countdownEndTick = 0;
    float m_countdownPanelOffsetX = 0.0f;
    float m_countdownPanelOffsetY = 0.0f;
    bool m_notificationContextMenuVisible = false;
    size_t m_notificationContextMenuIndex = static_cast<size_t>(-1);
    D2D1_RECT_F m_notificationContextMenuRect{};
    AppNotification m_notificationContextMenuItem;
    bool m_chatContextMenuVisible = false;
    size_t m_chatContextMenuIndex = static_cast<size_t>(-1);
    D2D1_RECT_F m_chatContextMenuRect{};
    bool m_userContextMenuVisible = false;
    size_t m_userContextMenuIndex = static_cast<size_t>(-1);
    D2D1_RECT_F m_userContextMenuRect{};
    bool m_countdownPresetContextMenuVisible = false;
    size_t m_countdownPresetContextMenuIndex = static_cast<size_t>(-1);
    D2D1_RECT_F m_countdownPresetContextMenuRect{};
    bool m_mapDisplayContextMenuVisible = false;
    D2D1_RECT_F m_mapDisplayContextMenuRect{};
    std::optional<MapContextMenu> m_mapContextMenu;
    bool m_draggingNotificationHistoryScrollbar = false;
    bool m_draggingNotificationHistoryContent = false;
    bool m_draggingNotificationHistoryPanel = false;
    float m_notificationHistoryOffsetX = 0.0f;
    float m_notificationHistoryOffsetY = 0.0f;
    bool m_responderChatCollapsed = false;
    bool m_responderChatInputFocused = false;
    bool m_canClearResponderChat = false;
    float m_responderChatOpenProgress = 1.0f;
    map_overlay_animation::Transition m_responderChatTransition;
    bool m_draggingResponderChatPanel = false;
    float m_responderChatOffsetX = 0.0f;
    float m_responderChatOffsetY = 0.0f;
    std::wstring m_responderChatDraft;
    bool m_showUsersPanel = false;
    bool m_usersPanelCollapsed = false;
    float m_usersPanelOpenProgress = 0.0f;
    map_overlay_animation::Transition m_usersPanelTransition;
    bool m_draggingUsersPanel = false;
    float m_usersPanelOffsetX = 0.0f;
    float m_usersPanelOffsetY = 0.0f;
    bool m_privateChatVisible = false;
    bool m_privateChatInputFocused = false;
    bool m_draggingPrivateChatPanel = false;
    OnlineUser m_privateChatUser;
    std::wstring m_privateChatDraft;
    float m_privateChatOffsetX = 0.0f;
    float m_privateChatOffsetY = 0.0f;
    ULONGLONG m_privateUnreadPulseUntilMs = 0;
    bool m_draggingToolbarPanel = false;
    float m_toolbarPanelOffsetX = 0.0f;
    float m_toolbarPanelOffsetY = 0.0f;
    bool m_draggingFpsCounter = false;
    float m_fpsCounterOffsetX = 0.0f;
    float m_fpsCounterOffsetY = 0.0f;
    bool m_draggingCommsIndicator = false;
    float m_commsIndicatorOffsetX = 0.0f;
    float m_commsIndicatorOffsetY = 0.0f;
    bool m_draggingRoadIncidentPanel = false;
    bool m_draggingRoadIncidentPanelScrollbar = false;
    bool m_draggingRoadIncidentDetailsScrollbar = false;
    float m_roadIncidentScrollbarDragOffset = 0.0f;
    float m_roadIncidentDetailsScrollbarDragOffset = 0.0f;
    float m_roadIncidentPanelOffsetX = 0.0f;
    float m_roadIncidentPanelOffsetY = 0.0f;
    float m_roadIncidentPanelScroll = 0.0f;
    float m_roadIncidentDetailsScroll = 0.0f;
    int m_roadIncidentSeverityIndex = 0;
    std::wstring m_roadIncidentSearch;
    std::vector<TrafficAlert> m_roadIncidentPanelAlerts;
    float m_notificationHistoryScroll = 0.0f;
    float m_notificationHistoryScrollbarDragOffset = 0.0f;
    D2D1_RECT_F m_lastActiveNotificationRect{};
    D2D1_RECT_F m_lastNotificationHistoryRect{};
    bool m_hasLastActiveNotificationRect = false;
    bool m_hasLastNotificationHistoryRect = false;
    MapOverlayUiRenderer m_overlayUi;
    ULONGLONG m_fpsLastSampleMs = 0;
    int m_fpsFrameCount = 0;
    double m_fpsValue = 0.0;
    int m_tileBitmapDecodesThisFrame = 0;
    bool m_pendingTileBitmapDecode = false;
    std::wstring m_diagnosticPaintTrace;

    ComPtr<ID2D1HwndRenderTarget> m_hwndRt;
    ComPtr<ID2D1RenderTarget> m_rt;
    ComPtr<ID2D1SolidColorBrush> m_severeBrush;
    ComPtr<ID2D1SolidColorBrush> m_moderateBrush;
    ComPtr<ID2D1SolidColorBrush> m_minorBrush;
    ComPtr<ID2D1SolidColorBrush> m_privateUnreadBrush;
    ComPtr<ID2D1SolidColorBrush> m_privateUnreadFillBrush;
    ComPtr<ID2D1SolidColorBrush> m_unknownBrush;
    ComPtr<ID2D1SolidColorBrush> m_selectedBrush;
    ComPtr<ID2D1SolidColorBrush> m_placeholderBrush;
    MapColourPalette m_mapColours = kClassicMapColours;
    ComPtr<ID2D1SolidColorBrush> m_mapGridBrush;
    ComPtr<ID2D1SolidColorBrush> m_borderBrush;
    ComPtr<ID2D1SolidColorBrush> m_outlineFillBrush;
    ComPtr<ID2D1SolidColorBrush> m_outlineStrokeBrush;
    ComPtr<ID2D1SolidColorBrush> m_panelBrush;
    ComPtr<ID2D1SolidColorBrush> m_textBrush;
    ComPtr<ID2D1SolidColorBrush> m_noteBrush;
    ComPtr<ID2D1SolidColorBrush> m_exclusionBrush;
    ComPtr<ID2D1SolidColorBrush> m_weatherWarningExclusionBrush;
    ComPtr<ID2D1SolidColorBrush> m_laneTileBrush;
    ComPtr<ID2D1SolidColorBrush> m_polygonFillBrush;
    ComPtr<ID2D1SolidColorBrush> m_polygonStrokeBrush;
    ComPtr<ID2D1SolidColorBrush> m_draftFillBrush;
    ComPtr<ID2D1SolidColorBrush> m_draftStrokeBrush;
    ComPtr<ID2D1SolidColorBrush> m_earthquakeBrush;
    ComPtr<ID2D1SolidColorBrush> m_weatherSystemBrush;
    ComPtr<ID2D1SolidColorBrush> m_forecastRingBrush;
    ComPtr<ID2D1SolidColorBrush> m_weatherWarningBrush;
    ComPtr<ID2D1SolidColorBrush> m_weatherWarningRedFillBrush;
    ComPtr<ID2D1SolidColorBrush> m_weatherWarningAmberFillBrush;
    ComPtr<ID2D1SolidColorBrush> m_weatherWarningYellowFillBrush;
    ComPtr<ID2D1Layer> m_weatherWarningExclusionLayer;
    ComPtr<ID2D1SolidColorBrush> m_floodBrush;
    ComPtr<ID2D1SolidColorBrush> m_roadBrush;
    ComPtr<ID2D1SolidColorBrush> m_roadCasingBrush;
    ComPtr<ID2D1SolidColorBrush> m_motorwayRoadLabelBrush;
    ComPtr<ID2D1SolidColorBrush> m_primaryRoadLabelBrush;
    ComPtr<ID2D1SolidColorBrush> m_otherRoadLabelBrush;
    ComPtr<ID2D1SolidColorBrush> m_areaLabelBrush;
    ComPtr<ID2D1SolidColorBrush> m_areaLabelGlowBrush;
    ComPtr<ID2D1SolidColorBrush> m_areaLabelBackgroundBrush;
    ComPtr<ID2D1SolidColorBrush> m_areaLabelTextBrush;
    ComPtr<ID2D1StrokeStyle> m_roadStrokeStyle;
    ComPtr<ID2D1StrokeStyle> m_forecastErrorStrokeStyle;
    ComPtr<ID2D1PathGeometry> m_alertPinGeometry;
    ComPtr<ID2D1PathGeometry> m_selectedAlertPinGeometry;
    ComPtr<IDWriteTextFormat> m_noteTextFormat;
    ComPtr<IDWriteTextFormat> m_compactMapLabelTextFormat;
    ComPtr<IDWriteTextFormat> m_areaLabelTextFormat;
    std::array<std::vector<CachedRoadLabelGroup>, 4> m_roadLabelGroupsByDetail;
    WeatherWarningGeometryCache m_weatherWarningGeometryCache;
    std::vector<WeatherWarningMarkerPlacement> m_weatherWarningMarkers;
    std::vector<std::unordered_map<size_t, WeatherWarningBadgeText>> m_weatherWarningBadgeText;
    std::shared_ptr<const std::vector<WeatherWarningTileSnapshot>> m_weatherWarningTileSnapshots;
    bool m_weatherWarningTileCacheEligible = false;
    std::array<float, 8> m_cityLabelTextWidths{};
    ComPtr<ID2D1Bitmap> m_sceneBitmap;
    ComPtr<ID2D1Bitmap> m_sceneBitmapBack;
    bool m_sceneCacheDirty = false;
    bool m_sceneCacheRefreshPending = false;
    bool m_sceneCacheBuildInFlight = false;
    ULONGLONG m_sceneCacheAllowDirtyUntilMs = 0;
    ULONGLONG m_sceneCacheLastRebuildMs = 0;
    int m_sceneBitmapWidth = 0;
    int m_sceneBitmapHeight = 0;
    int m_sceneViewportWidth = 0;
    int m_sceneViewportHeight = 0;
    int m_sceneBitmapZoom = kDefaultZoom;
    WorldPoint m_sceneBitmapCenterWorld{};
    bool m_hasOverlayClip = false;
    D2D1_RECT_F m_overlayClip{};
    std::vector<BoundaryRing> m_ukBoundaryRings;
    std::vector<BoundaryRing> m_worldBoundaryRings;
    std::unordered_map<SceneTileKey, SceneTileEntry, SceneTileKeyHash> m_sceneTiles;
    uint64_t m_sceneTileGeneration = 1;
    int m_sceneTileBuildsInFlight = 0;
    std::unordered_map<SceneTileKey, SceneTileEntry, SceneTileKeyHash> m_weatherWarningTiles;
    uint64_t m_weatherWarningTileGeneration = 1;
    int m_weatherWarningTileBuildsInFlight = 0;

    std::mutex m_tileMutex;
    std::unordered_map<TileKey, std::shared_ptr<TileEntry>, TileKeyHash> m_tiles;
    std::unordered_map<std::wstring, ComPtr<ID2D1Bitmap>> m_laneBitmaps;
};

MapView::MapView() : m_impl(std::make_unique<Impl>())
{
}

MapView::~MapView() = default;

MapView::MapView(MapView&&) noexcept = default;
MapView& MapView::operator=(MapView&&) noexcept = default;

bool MapView::Create(HWND parent, int x, int y, int w, int h)
{
    return m_impl->Create(parent, x, y, w, h);
}

HWND MapView::Hwnd() const
{
    return m_impl->Hwnd();
}

void MapView::SetSelectCallback(SelectCallback cb)
{
    m_impl->SetSelectCallback(std::move(cb));
}

void MapView::SetEventSelectCallback(EventSelectCallback cb)
{
    m_impl->SetEventSelectCallback(std::move(cb));
}

void MapView::SetIncidentDeselectCallback(IncidentDeselectCallback cb)
{
    m_impl->SetIncidentDeselectCallback(std::move(cb));
}

void MapView::SetEventActionCallback(EventActionCallback cb)
{
    m_impl->SetEventActionCallback(std::move(cb));
}

void MapView::SetNoteCreateCallback(NoteCreateCallback cb)
{
    m_impl->SetNoteCreateCallback(std::move(cb));
}

void MapView::SetNoteUpdateCallback(NoteUpdateCallback cb)
{
    m_impl->SetNoteUpdateCallback(std::move(cb));
}

void MapView::SetNoteDeleteCallback(NoteDeleteCallback cb)
{
    m_impl->SetNoteDeleteCallback(std::move(cb));
}

void MapView::SetPolygonPointCallback(PolygonPointCallback cb)
{
    m_impl->SetPolygonPointCallback(std::move(cb));
}

void MapView::SetPolygonPointMoveCallback(PolygonPointMoveCallback cb)
{
    m_impl->SetPolygonPointMoveCallback(std::move(cb));
}

void MapView::SetPolygonPointDeleteCallback(PolygonPointDeleteCallback cb)
{
    m_impl->SetPolygonPointDeleteCallback(std::move(cb));
}

void MapView::SetPolygonClearCallback(PolygonClearCallback cb)
{
    m_impl->SetPolygonClearCallback(std::move(cb));
}

void MapView::SetNotificationHistoryClearCallback(NotificationHistoryClearCallback cb)
{
    m_impl->SetNotificationHistoryClearCallback(std::move(cb));
}

void MapView::SetNotificationHistoryActivateCallback(NotificationHistoryActivateCallback cb)
{
    m_impl->SetNotificationHistoryActivateCallback(std::move(cb));
}

void MapView::SetNotificationHistoryDeleteCallback(NotificationHistoryDeleteCallback cb)
{
    m_impl->SetNotificationHistoryDeleteCallback(std::move(cb));
}

void MapView::SetNotificationHistoryActionCallback(NotificationHistoryActionCallback cb)
{
    m_impl->SetNotificationHistoryActionCallback(std::move(cb));
}

void MapView::SetChatSendCallback(ChatSendCallback cb)
{
    m_impl->SetChatSendCallback(std::move(cb));
}

void MapView::SetPrivateChatSendCallback(PrivateChatSendCallback cb)
{
    m_impl->SetPrivateChatSendCallback(std::move(cb));
}

void MapView::SetPrivateChatStateCallback(PrivateChatStateCallback cb)
{
    m_impl->SetPrivateChatStateCallback(std::move(cb));
}

void MapView::SetCountdownPresetsChangedCallback(CountdownPresetsChangedCallback cb)
{
    m_impl->SetCountdownPresetsChangedCallback(std::move(cb));
}

void MapView::SetChatClearCallback(ChatClearCallback cb)
{
    m_impl->SetChatClearCallback(std::move(cb));
}

void MapView::SetChatMessageActionCallback(ChatMessageActionCallback cb)
{
    m_impl->SetChatMessageActionCallback(std::move(cb));
}

void MapView::SetUserActionCallback(UserActionCallback cb)
{
    m_impl->SetUserActionCallback(std::move(cb));
}

void MapView::SetPanelCloseCallback(PanelCloseCallback cb)
{
    m_impl->SetPanelCloseCallback(std::move(cb));
}

void MapView::SetMapDisplayModeCallback(MapDisplayModeCallback cb)
{
    m_impl->SetMapDisplayModeCallback(std::move(cb));
}

void MapView::SetIrelandVisibilityCallback(IrelandVisibilityCallback cb)
{
    m_impl->SetIrelandVisibilityCallback(std::move(cb));
}

void MapView::SetOverlayPositionsChangedCallback(OverlayPositionsChangedCallback cb)
{
    m_impl->SetOverlayPositionsChangedCallback(std::move(cb));
}

void MapView::SetRoadIncidentFilterCallback(RoadIncidentFilterCallback cb)
{
    m_impl->SetRoadIncidentFilterCallback(std::move(cb));
}

void MapView::SetAllIncidentsCallbacks(AllIncidentsSelectCallback select, AllIncidentsRefreshCallback refresh,
    AllIncidentsReadChangedCallback readChanged)
{
    m_impl->SetAllIncidentsCallbacks(std::move(select), std::move(refresh), std::move(readChanged));
}

void MapView::ShowAllIncidents()
{
    m_impl->ShowAllIncidents();
}

bool MapView::AllIncidentsVisible() const
{
    return m_impl->AllIncidentsVisible();
}

void MapView::RestoreAllIncidentsReadState(const json& document, bool syncEnabled)
{
    m_impl->RestoreAllIncidentsReadState(document, syncEnabled);
}

json MapView::AllIncidentsReadStateDocument(bool forSync) const
{
    return m_impl->AllIncidentsReadStateDocument(forSync);
}

bool MapView::MergeAllIncidentsReadState(const json& document)
{
    return m_impl->MergeAllIncidentsReadState(document);
}

bool MapView::SetAllIncidentsSnapshot(AllIncidentsTab tab, const std::string& source, std::unordered_set<std::wstring> keys)
{
    return m_impl->SetAllIncidentsSnapshot(tab, source, std::move(keys));
}

void MapView::SetAllIncidentsRows(AllIncidentsTab tab, std::vector<AllIncidentsRow> rows)
{
    m_impl->SetAllIncidentsRows(tab, std::move(rows));
}

bool MapView::ClearAllIncidentsSelections()
{
    return m_impl->ClearAllIncidentsSelections();
}

void MapView::SetRoadDepictionsCallback(RoadDepictionsCallback callback)
{
    m_impl->SetRoadDepictionsCallback(std::move(callback));
}

void MapView::ShowRoadDepictions()
{
    m_impl->ShowRoadDepictions();
}

void MapView::SetRoadDepictionChoices(std::vector<RoadDepictionChoice> choices)
{
    m_impl->SetRoadDepictionChoices(std::move(choices));
}

void MapView::ClearRoadDepictionsInput()
{
    m_impl->ClearRoadDepictionsInput();
}

void MapView::SetChatClearEnabled(bool enabled)
{
    m_impl->SetChatClearEnabled(enabled);
}

void MapView::SetAlerts(const std::vector<TrafficAlert>& alerts)
{
    m_impl->SetAlerts(alerts);
}

void MapView::SetIncidentOverlayVisible(bool visible)
{
    m_impl->SetIncidentOverlayVisible(visible);
}

void MapView::SetRoadIncidentPanelAlerts(const std::vector<TrafficAlert>& alerts)
{
    m_impl->SetRoadIncidentPanelAlerts(alerts);
}

void MapView::SetRoadIncidentPanelFilter(const std::wstring& searchText, int severityIndex)
{
    m_impl->SetRoadIncidentPanelFilter(searchText, severityIndex);
}

void MapView::SetRoadIncidentPanelVisible(bool visible)
{
    m_impl->SetRoadIncidentPanelVisible(visible);
}

void MapView::SetNotes(const std::vector<MapNote>& notes)
{
    m_impl->SetNotes(notes);
}

void MapView::SetChatMessages(const std::vector<ChatMessage>& messages)
{
    m_impl->SetChatMessages(messages);
}

void MapView::SetPrivateMessages(const std::vector<PrivateMessage>& messages)
{
    m_impl->SetPrivateMessages(messages);
}

void MapView::SetPrivateMessageUnreadCounts(const std::unordered_map<std::wstring, size_t>& unreadCounts)
{
    m_impl->SetPrivateMessageUnreadCounts(unreadCounts);
}

void MapView::SetOnlineUsers(const std::vector<OnlineUser>& users, bool stale)
{
    m_impl->SetOnlineUsers(users, stale);
}

void MapView::OpenPrivateChat(const OnlineUser& user)
{
    m_impl->OpenPrivateChat(user);
}

void MapView::SetUsersVisible(bool visible)
{
    m_impl->SetUsersVisible(visible);
}

void MapView::SetNotificationPolygons(const std::vector<GeoPolygon>& polygons)
{
    m_impl->SetNotificationPolygons(polygons);
}

void MapView::SetNotificationPolygonsVisible(bool visible)
{
    m_impl->SetNotificationPolygonsVisible(visible);
}

void MapView::SetActiveNotificationPolygonIndex(size_t index)
{
    m_impl->SetActiveNotificationPolygonIndex(index);
}

void MapView::SetDraftPolygon(const std::vector<GeoPoint>& points)
{
    m_impl->SetDraftPolygon(points);
}

void MapView::SetPolygonCaptureActive(bool active)
{
    m_impl->SetPolygonCaptureActive(active);
}

void MapView::SetEarthquakes(const std::vector<EarthquakeEvent>& earthquakes)
{
    m_impl->SetEarthquakes(earthquakes);
}

void MapView::SetEarthquakeOverlayVisible(bool visible)
{
    m_impl->SetEarthquakeOverlayVisible(visible);
}

void MapView::SetWeatherSystems(const std::vector<WeatherSystemEvent>& systems)
{
    m_impl->SetWeatherSystems(systems);
}

void MapView::SetWeatherSystemOverlayVisible(bool visible)
{
    m_impl->SetWeatherSystemOverlayVisible(visible);
}

void MapView::SetWeatherRadarVisible(bool visible)
{
    m_impl->SetWeatherRadarVisible(visible);
}

void MapView::SetWeatherWarnings(const std::vector<WeatherWarningEvent>& warnings)
{
    m_impl->SetWeatherWarnings(warnings);
}

void MapView::SetWeatherWarningOverlayVisible(bool visible)
{
    m_impl->SetWeatherWarningOverlayVisible(visible);
}

void MapView::SetWeatherWarningPolygonsVisible(bool visible)
{
    m_impl->SetWeatherWarningPolygonsVisible(visible);
}

void MapView::SetFloods(const std::vector<FloodEvent>& floods)
{
    m_impl->SetFloods(floods);
}

void MapView::SetFloodOverlayVisible(bool visible)
{
    m_impl->SetFloodOverlayVisible(visible);
}

void MapView::SetColourPalette(const MapColourPalette& palette)
{
    m_impl->SetColourPalette(palette);
}

void MapView::SetAreaLabelsVisible(bool visible)
{
    m_impl->SetAreaLabelsVisible(visible);
}

void MapView::SetRoadDepictionsVisible(bool visible)
{
    m_impl->SetRoadDepictionsVisible(visible);
}

bool MapView::LoadRoadDepictionsFromFile(
    const std::filesystem::path& path,
    std::wstring* errorOut,
    const std::unordered_set<std::wstring>* allowedLabels)
{
    return m_impl->LoadRoadDepictionsFromFile(path, errorOut, allowedLabels);
}

std::vector<std::wstring> MapView::RoadDepictionLabels() const
{
    return m_impl->RoadDepictionLabels();
}

void MapView::SetHiddenRoadDepictions(const std::unordered_set<std::wstring>& hiddenRoadLabels)
{
    m_impl->SetHiddenRoadDepictions(hiddenRoadLabels);
}

void MapView::SetDisplayWorldMap(bool visible)
{
    m_impl->SetDisplayWorldMap(visible);
}

void MapView::SetIrelandVisible(bool visible)
{
    m_impl->SetIrelandVisible(visible);
}

void MapView::SetFpsCounterVisible(bool visible)
{
    m_impl->SetFpsCounterVisible(visible);
}

void MapView::SetToolbarVisible(bool visible)
{
    m_impl->SetToolbarVisible(visible);
}

void MapView::SetCountdownVisible(bool visible)
{
    m_impl->SetCountdownVisible(visible);
}

void MapView::SetCommsIndicatorVisible(bool visible)
{
    m_impl->SetCommsIndicatorVisible(visible);
}

void MapView::SetOverlayPositions(const MapOverlayPositions& positions)
{
    m_impl->SetOverlayPositions(positions);
}

MapOverlayPositions MapView::OverlayPositions() const
{
    return m_impl->OverlayPositions();
}

void MapView::SetCountdownPresets(const std::array<std::wstring, 3>& presets)
{
    m_impl->SetCountdownPresets(presets);
}

void MapView::SetNotificationAvoidanceEnabled(bool enabled)
{
    m_impl->SetNotificationAvoidanceEnabled(enabled);
}

void MapView::SetActiveNotification(const AppNotification& notification)
{
    m_impl->SetActiveNotification(notification);
}

void MapView::ClearActiveNotification()
{
    m_impl->ClearActiveNotification();
}

void MapView::SetNotificationHistory(const std::vector<AppNotification>& notifications)
{
    m_impl->SetNotificationHistory(notifications);
}

void MapView::SetNotificationHistoryVisible(bool visible)
{
    m_impl->SetNotificationHistoryVisible(visible);
}

void MapView::SetSelectedId(const std::wstring& id)
{
    m_impl->SetSelectedId(id);
}

void MapView::CenterOnAlert(const std::wstring& id, bool besideAllIncidents)
{
    m_impl->CenterOnAlert(id, besideAllIncidents);
}

void MapView::FitToPoints(const std::vector<GeoPoint>& points, int singlePointZoom, bool besideAllIncidents)
{
    m_impl->FitToPoints(points, singlePointZoom, besideAllIncidents);
}

void MapView::FitToAlerts()
{
    m_impl->FitToAlerts();
}

bool MapView::LoadUkBoundaryFromFile(const std::filesystem::path& path, std::wstring* errorOut)
{
    return m_impl->LoadUkBoundaryFromFile(path, errorOut);
}

bool MapView::LoadWorldBoundaryFromFile(const std::filesystem::path& path, std::wstring* errorOut)
{
    return m_impl->LoadWorldBoundaryFromFile(path, errorOut);
}
