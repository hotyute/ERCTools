#pragma once

#include "map/map_overlay_ui.h"
#include <array>
#include <string_view>

struct RoadDepictionChoice
{
    std::wstring label;
    bool visible = true;
};

// The overlay handles input and presentation; MainWindow owns the saved choices.
class RoadDepictionsOverlay
{
public:
    enum class Action { None, Redraw, Close, ToggleRoad, AddRoads, RemoveRoad, ShowAll, HideAll };
    struct Request
    {
        Action action = Action::None;
        std::wstring text;
    };

    static constexpr size_t MaxInputLength = 1024;

    void Show();
    void Hide();
    bool Visible() const { return m_visible; }
    void SetChoices(std::vector<RoadDepictionChoice> choices);
    void ClearInput();
    void SetPosition(float x, float y);
    float OffsetX() const { return m_x; }
    float OffsetY() const { return m_y; }

    bool HitTest(int width, int height, int x, int y) const;
    Request PointerDown(int width, int height, int x, int y);
    bool PointerMove(int width, int height, int x, int y);
    bool EndPointer(); // True if the panel was moved.
    bool Scroll(int width, int height, int x, int y, short delta);
    Request KeyDown(int width, int height, WPARAM key, bool shift, bool control);
    bool InputFocused(int width, int height) const;
    bool InsertText(std::wstring_view text);
    void Draw(int width, int height, POINT hover, bool pressed, bool focused,
        bool roadLayerVisible, bool worldMap, ID2D1RenderTarget* target, MapOverlayUiRenderer& ui);

private:
    static constexpr size_t NoRoad = static_cast<size_t>(-1);
    enum class Drag { None, Panel, List };
    enum class Focus { Tabs, List, Input, Add, ShowAll, HideAll, Collapse, Close, Count };
    enum class RoadTab : size_t { M, A, B, Misc, Count };
    static constexpr size_t TabCount = static_cast<size_t>(RoadTab::Count);

    struct TabState
    {
        std::vector<RoadDepictionChoice> choices;
        size_t focusedRoad = NoRoad;
        float scroll = 0.0f;
    };

    struct Layout
    {
        D2D1_RECT_F panel{};
        D2D1_RECT_F title{};
        D2D1_RECT_F close{};
        D2D1_RECT_F collapse{};
        std::array<D2D1_RECT_F, TabCount> tabs{};
        D2D1_RECT_F help{};
        D2D1_RECT_F list{};
        D2D1_RECT_F track{};
        D2D1_RECT_F input{};
        D2D1_RECT_F add{};
        D2D1_RECT_F showAll{};
        D2D1_RECT_F hideAll{};
        bool canExpand = false;
        bool expanded = false;
    };

    static RoadTab TabForRoad(std::wstring_view label);
    const TabState& ActiveTab() const { return m_tabs[m_tab]; }
    TabState& ActiveTab() { return m_tabs[m_tab]; }
    bool HasRoads() const;
    Layout Arrange(int width, int height, bool boundsOnly = false) const;
    D2D1_RECT_F RoadRow(const Layout& layout, size_t index) const;
    float MaxScroll(const Layout& layout) const;
    bool MoveScrollbar(const Layout& layout, float y);
    void RevealFocusedRoad(const Layout& layout);
    bool CanAdd() const;
    Request Activate(Focus focus, const Layout& layout);

    std::array<TabState, TabCount> m_tabs;
    size_t m_tab = 0;
    std::wstring m_input;
    size_t m_cursor = 0;
    float m_x = 0.0f;
    float m_y = 0.0f;
    float m_thumbOffset = 0.0f;
    POINT m_lastPointer{};
    Drag m_drag = Drag::None;
    Focus m_focus = Focus::List;
    bool m_selectAll = false;
    bool m_moved = false;
    bool m_visible = false;
    bool m_collapsed = false;
};
