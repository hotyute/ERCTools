#pragma once

#include "map/map_overlay_ui.h"
#include "../../../shared/incident_read_state.h"
#include <array>

enum class AllIncidentsTab : size_t
{
    Roads,
    Earthquakes,
    WeatherSystems,
    WeatherWarnings,
    Floods,
    Count
};

struct AllIncidentsRow
{
    std::wstring id;
    std::wstring title;
    std::wstring subtitle;
    std::wstring details;
    std::wstring roadSeverity;
    bool excluded = false;
    // Some feeds use generated row IDs. Track those by their stable incident key.
    std::wstring unreadKey;

    const std::wstring& UnreadKey() const { return unreadKey.empty() ? id : unreadKey; }
};

// Display and interaction state only. MainWindow owns the filtered feeds and
// handles requests to refresh a source or focus a selected incident.
class AllIncidentsOverlay
{
public:
    static constexpr size_t TabCount = static_cast<size_t>(AllIncidentsTab::Count);

    enum class Action { None, Redraw, LayoutChanged, Close, Refresh, Select };
    struct Request
    {
        Action action = Action::None;
        AllIncidentsTab tab = AllIncidentsTab::Roads;
        std::wstring id;
        bool readStateChanged = false;
    };

    struct RowTarget
    {
        AllIncidentsTab tab = AllIncidentsTab::Count;
        std::wstring id;
        bool excluded = false;
        std::wstring unreadKey; // Empty when the row has no unread action.
    };

    struct SeverityBrushes
    {
        ID2D1Brush* severe;
        ID2D1Brush* moderate;
        ID2D1Brush* minor;
        ID2D1Brush* unknown;
    };

    struct LayoutState
    {
        bool visible = false;
        bool collapsed = false;
        AllIncidentsTab tab = AllIncidentsTab::Roads;
    };

    bool Show(); // True if the displayed layout changed.
    void Hide();
    bool Visible() const { return m_visible; }
    LayoutState SavedLayout() const;
    void RestoreLayout(const LayoutState& state);
    void RestoreReadState(const json& document, bool syncEnabled);
    json ReadStateDocument(bool forSync = false) const;
    bool MergeRemoteReadState(const json& document);
    bool SetIncidentSnapshot(AllIncidentsTab tab, const std::string& source, std::unordered_set<std::wstring> keys);
    void SetRows(AllIncidentsTab tab, std::vector<AllIncidentsRow> rows);
    bool ClearSelections();

    void SetPosition(float x, float y);
    float OffsetX() const { return m_x; }
    float OffsetY() const { return m_y; }

    D2D1_RECT_F Bounds(int width, int height) const;
    bool HitTest(int width, int height, int x, int y) const;
    RowTarget HitTestRow(int width, int height, int x, int y) const;
    Request MarkUnreadAsRead(AllIncidentsTab tab, const std::wstring& key);
    Request PointerDown(int width, int height, int x, int y, MapOverlayUiRenderer& ui);
    bool PointerMove(int width, int height, int x, int y, MapOverlayUiRenderer& ui);
    bool EndPointer(); // True if the panel was moved.
    bool Scroll(int width, int height, int x, int y, short delta, MapOverlayUiRenderer& ui);
    Request KeyDown(int width, int height, WPARAM key);
    void Draw(int width, int height, POINT hover, bool pressed,
        ID2D1RenderTarget* target, MapOverlayUiRenderer& ui, const SeverityBrushes& severityBrushes);

private:
    static constexpr size_t NoRow = static_cast<size_t>(-1);
    enum class Drag { None, Panel, List, Details };

    struct FeedState
    {
        std::unordered_set<std::wstring> currentKeys;
        // Keep missing keys in memory so a brief feed gap can't undo a read.
        std::unordered_map<std::wstring, incident_reads::Status> known;
        std::unordered_set<std::wstring> pendingReads;
    };

    struct TabState
    {
        std::vector<AllIncidentsRow> rows;
        std::unordered_map<std::string, FeedState> feeds;
        std::unordered_set<std::wstring> unreadKeys;
        size_t visibleUnread = 0;
        size_t selected = NoRow;
        float listScroll = 0.0f;
        float detailsScroll = 0.0f;
    };

    struct Layout
    {
        D2D1_RECT_F panel{};
        D2D1_RECT_F title{};
        D2D1_RECT_F close{};
        D2D1_RECT_F toggle{};
        D2D1_RECT_F refresh{};
        std::array<D2D1_RECT_F, TabCount> tabs{};
        D2D1_RECT_F list{};
        D2D1_RECT_F listTrack{};
        D2D1_RECT_F detailsTitle{};
        D2D1_RECT_F details{};
        D2D1_RECT_F detailsTrack{};
        bool canExpand = false;
        bool expanded = false;
    };

    struct ScrollRange
    {
        D2D1_RECT_F viewport{};
        D2D1_RECT_F track{};
        float content = 0.0f;
        float Maximum() const;
    };

    Layout Arrange(int width, int height, bool boundsOnly = false) const;
    TabState& ActiveTab() { return m_tabs[m_tab]; }
    const TabState& ActiveTab() const { return m_tabs[m_tab]; }
    size_t RowAtPoint(const Layout& layout, int x, int y) const;
    float DetailsHeight(float width, MapOverlayUiRenderer& ui);
    ScrollRange GetScrollRange(const Layout& layout, Drag kind, MapOverlayUiRenderer& ui);
    float& ScrollOffset(Drag kind);
    bool MoveScrollbar(const ScrollRange& range, float y, float& offset) const;
    Request SelectRow(size_t row, const Layout& layout);
    bool MarkRead(TabState& state, const std::wstring& key);
    size_t UnreadCount() const;
    float CollapsedWidth() const;
    static void UpdateUnreadKeys(TabState& state);
    static void UpdateVisibleUnread(TabState& state);

    std::array<TabState, TabCount> m_tabs;
    size_t m_tab = 0;
    float m_x = 0.0f;
    float m_y = 0.0f;
    float m_detailsWidth = -1.0f;
    float m_detailsHeight = 0.0f;
    Drag m_drag = Drag::None;
    POINT m_lastPointer{};
    float m_thumbOffset = 0.0f;
    bool m_moved = false;
    bool m_visible = false;
    bool m_collapsed = false;
    bool m_syncReadState = false;
};
