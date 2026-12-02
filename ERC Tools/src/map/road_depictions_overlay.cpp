#include "map/road_depictions_overlay.h"

namespace
{
constexpr float kMargin = 12.0f;
constexpr float kHeaderHeight = 46.0f;
constexpr float kTabHeight = 30.0f;
constexpr float kTabInset = 8.0f;
constexpr float kRowHeight = 31.0f;
constexpr float kButtonHeight = 29.0f;
constexpr float kGap = 6.0f;

float Height(const D2D1_RECT_F& rect) { return rect.bottom - rect.top; }
float Width(const D2D1_RECT_F& rect) { return rect.right - rect.left; }

bool Contains(const D2D1_RECT_F& rect, int x, int y)
{
    return x >= rect.left && x < rect.right && y >= rect.top && y < rect.bottom;
}

float ExpandedWidth(int width) { return std::min(356.0f, width - 2.0f * kMargin); }
float PreferredLeft(int width) { return (width - ExpandedWidth(width)) * 0.56f; }
float PreferredTop(int height) { return kMargin + std::clamp((height - 330.0f) * 0.12f, 0.0f, 48.0f); }

D2D1_RECT_F RemoveButton(const D2D1_RECT_F& row)
{
    return D2D1::RectF(row.right - 67.0f, row.top + 3.0f, row.right, row.bottom - 3.0f);
}
}

void RoadDepictionsOverlay::Show()
{
    m_visible = true;
    m_collapsed = false;
    m_focus = HasRoads() ? Focus::List : Focus::Input;
    m_selectAll = false;
}

void RoadDepictionsOverlay::Hide()
{
    m_visible = false;
    EndPointer();
}

void RoadDepictionsOverlay::SetChoices(std::vector<RoadDepictionChoice> choices)
{
    std::array<std::vector<RoadDepictionChoice>, TabCount> grouped;
    for (auto& choice : choices) {
        const auto tab = static_cast<size_t>(TabForRoad(choice.label));
        grouped[tab].push_back(std::move(choice));
    }
    for (size_t i = 0; i < TabCount; ++i) {
        auto& state = m_tabs[i];
        auto& next = grouped[i];
        if (next.empty()) {
            state.focusedRoad = NoRoad;
            state.scroll = 0.0f;
        }
        else if (state.focusedRoad < state.choices.size()) {
            const auto& label = state.choices[state.focusedRoad].label;
            const auto it = std::find_if(next.begin(), next.end(),
                [&label](const RoadDepictionChoice& item) { return item.label == label; });
            state.focusedRoad = it != next.end() ? static_cast<size_t>(it - next.begin())
                : std::min(state.focusedRoad, next.size() - 1);
        }
        state.choices = std::move(next);
    }
}

RoadDepictionsOverlay::RoadTab RoadDepictionsOverlay::TabForRoad(std::wstring_view label)
{
    // Group by signed road number: A1(M) is still an A-number here.
    const auto number = label.find_first_not_of(L' ', 1);
    if (number == std::wstring_view::npos || label[number] < L'0' || label[number] > L'9')
        return RoadTab::Misc;
    switch (label.front()) {
    case L'M': case L'm': return RoadTab::M;
    case L'A': case L'a': return RoadTab::A;
    case L'B': case L'b': return RoadTab::B;
    default: return RoadTab::Misc;
    }
}

bool RoadDepictionsOverlay::HasRoads() const
{
    return std::any_of(m_tabs.begin(), m_tabs.end(), [](const TabState& tab) { return !tab.choices.empty(); });
}

void RoadDepictionsOverlay::ClearInput()
{
    m_input.clear();
    m_cursor = 0;
    m_selectAll = false;
    m_focus = Focus::Input;
}

void RoadDepictionsOverlay::SetPosition(float x, float y)
{
    m_x = std::isfinite(x) ? x : 0.0f;
    m_y = std::isfinite(y) ? y : 0.0f;
}

RoadDepictionsOverlay::Layout RoadDepictionsOverlay::Arrange(int width, int height, bool boundsOnly) const
{
    Layout layout;
    constexpr float collapsedWidth = 201.0f;
    if (!m_visible || width < collapsedWidth + 2.0f * kMargin || height < kHeaderHeight + 2.0f * kMargin)
        return layout;

    const float expandedWidth = ExpandedWidth(width);
    constexpr float tabSpace = kTabHeight + kTabInset + 2.0f;
    const float expandedHeight = std::min(height - 2.0f * kMargin,
        std::clamp(height * 0.55f, 335.0f, 455.0f) + tabSpace);
    layout.canExpand = expandedWidth >= 268.0f && expandedHeight >= 204.0f + tabSpace;
    layout.expanded = layout.canExpand && !m_collapsed;
    const float panelWidth = layout.expanded ? expandedWidth : collapsedWidth;
    const float panelHeight = layout.expanded ? expandedHeight : kHeaderHeight;
    const float x = std::clamp(PreferredLeft(width) + m_x, kMargin, width - kMargin - panelWidth);
    const float y = std::clamp(PreferredTop(height) + m_y, kMargin, height - kMargin - panelHeight);
    const float right = x + panelWidth;
    const float bottom = y + panelHeight;
    layout.panel = D2D1::RectF(x, y, right, bottom);
    if (boundsOnly)
        return layout;

    const float left = x + kMargin;
    layout.close = D2D1::RectF(right - 36.0f, y + 9.0f, right - 10.0f, y + 37.0f);
    layout.collapse = D2D1::RectF(right - 68.0f, layout.close.top, right - 42.0f, layout.close.bottom);
    layout.title = D2D1::RectF(left, y + 12.0f, layout.collapse.left - 4.0f, y + 38.0f);
    if (!layout.expanded)
        return layout;

    const float contentRight = right - kMargin;
    const float bulkTop = bottom - kMargin - kButtonHeight;
    const float inputTop = bulkTop - kGap - kButtonHeight;
    const float mid = (left + contentRight) * 0.5f;
    const float tabTop = y + kHeaderHeight;
    const float tabBottom = tabTop + kTabHeight;
    const float tabWidth = (contentRight - left - (TabCount - 1) * kGap) / TabCount;
    for (size_t i = 0; i < TabCount; ++i) {
        const float tabLeft = left + i * (tabWidth + kGap);
        layout.tabs[i] = D2D1::RectF(tabLeft, tabTop, tabLeft + tabWidth, tabBottom);
    }
    layout.help = D2D1::RectF(left, tabBottom + kTabInset, contentRight, tabBottom + kTabInset + 18.0f);
    layout.list = D2D1::RectF(left, layout.help.bottom + 4.0f, contentRight - 12.0f, inputTop - 9.0f);
    layout.track = D2D1::RectF(contentRight - 8.0f, layout.list.top, contentRight, layout.list.bottom);
    layout.input = D2D1::RectF(left, inputTop, contentRight - 83.0f, inputTop + kButtonHeight);
    layout.add = D2D1::RectF(layout.input.right + kGap, inputTop, contentRight, layout.input.bottom);
    layout.showAll = D2D1::RectF(left, bulkTop, mid - kGap * 0.5f, bottom - kMargin);
    layout.hideAll = D2D1::RectF(mid + kGap * 0.5f, bulkTop, contentRight, layout.showAll.bottom);
    return layout;
}

bool RoadDepictionsOverlay::HitTest(int width, int height, int x, int y) const
{
    return m_visible && Contains(Arrange(width, height, true).panel, x, y);
}

D2D1_RECT_F RoadDepictionsOverlay::RoadRow(const Layout& layout, size_t index) const
{
    const float y = layout.list.top + index * kRowHeight - ActiveTab().scroll;
    return D2D1::RectF(layout.list.left, y, layout.list.right, y + kRowHeight);
}

float RoadDepictionsOverlay::MaxScroll(const Layout& layout) const
{
    return std::max(0.0f, ActiveTab().choices.size() * kRowHeight - Height(layout.list));
}

bool RoadDepictionsOverlay::MoveScrollbar(const Layout& layout, float y)
{
    auto& tab = ActiveTab();
    const auto thumb = MapOverlayUiRenderer::ScrollbarThumbRect(
        layout.track, tab.choices.size() * kRowHeight, Height(layout.list), tab.scroll);
    const float travel = Height(layout.track) - Height(thumb);
    const float maxScroll = MaxScroll(layout);
    if (maxScroll <= 0.0f || travel <= 0.0f)
        return false;
    const float next = std::clamp((y - layout.track.top - m_thumbOffset) / travel, 0.0f, 1.0f) * maxScroll;
    const bool changed = tab.scroll != next;
    tab.scroll = next;
    return changed;
}

void RoadDepictionsOverlay::RevealFocusedRoad(const Layout& layout)
{
    auto& tab = ActiveTab();
    if (tab.focusedRoad >= tab.choices.size())
        return;
    const float top = tab.focusedRoad * kRowHeight;
    const float minimum = std::max(0.0f, top - std::max(0.0f, Height(layout.list) - kRowHeight));
    tab.scroll = std::clamp(std::clamp(tab.scroll, minimum, top), 0.0f, MaxScroll(layout));
}

bool RoadDepictionsOverlay::CanAdd() const
{
    return m_input.find_first_not_of(L" \t,;") != std::wstring::npos;
}

RoadDepictionsOverlay::Request RoadDepictionsOverlay::Activate(Focus focus, const Layout& layout)
{
    auto& tab = ActiveTab();
    switch (focus) {
    case Focus::Close: return { Action::Close };
    case Focus::Collapse:
        if (layout.canExpand)
            m_collapsed = !m_collapsed;
        break;
    case Focus::Tabs:
        m_focus = Focus::List;
        if (tab.focusedRoad == NoRoad && !tab.choices.empty()) {
            const float scroll = std::clamp(tab.scroll, 0.0f, MaxScroll(layout));
            tab.focusedRoad = static_cast<size_t>(scroll / kRowHeight);
        }
        RevealFocusedRoad(layout);
        break;
    case Focus::List:
        if (tab.focusedRoad < tab.choices.size())
            return { Action::ToggleRoad, tab.choices[tab.focusedRoad].label };
        break;
    case Focus::Input:
    case Focus::Add:
        if (CanAdd())
            return { Action::AddRoads, m_input };
        break;
    case Focus::ShowAll:
        if (HasRoads())
            return { Action::ShowAll };
        break;
    case Focus::HideAll:
        if (HasRoads())
            return { Action::HideAll };
        break;
    case Focus::Count: break;
    }
    return { Action::Redraw };
}

RoadDepictionsOverlay::Request RoadDepictionsOverlay::PointerDown(int width, int height, int x, int y)
{
    const auto layout = Arrange(width, height);
    if (!Contains(layout.panel, x, y))
        return {};
    if (Contains(layout.close, x, y))
        return Activate(Focus::Close, layout);
    if (Contains(layout.collapse, x, y)) {
        m_focus = Focus::Collapse;
        return Activate(m_focus, layout);
    }
    if (y < layout.panel.top + kHeaderHeight) {
        m_drag = Drag::Panel;
        m_lastPointer = { x, y };
        return { Action::Redraw };
    }
    if (!layout.expanded)
        return {};
    for (size_t i = 0; i < TabCount; ++i) {
        if (Contains(layout.tabs[i], x, y)) {
            m_tab = i;
            m_focus = Focus::Tabs;
            m_selectAll = false;
            return { Action::Redraw };
        }
    }
    if (Contains(layout.input, x, y)) {
        m_focus = Focus::Input;
        m_cursor = m_input.size();
        m_selectAll = false;
        return { Action::Redraw };
    }
    if (Contains(layout.add, x, y))
        m_focus = Focus::Add;
    else if (Contains(layout.showAll, x, y))
        m_focus = Focus::ShowAll;
    else if (Contains(layout.hideAll, x, y))
        m_focus = Focus::HideAll;
    else {
        auto& tab = ActiveTab();
        const float maxScroll = MaxScroll(layout);
        tab.scroll = std::clamp(tab.scroll, 0.0f, maxScroll);
        if (Contains(layout.track, x, y) && maxScroll > 0.0f) {
            const auto thumb = MapOverlayUiRenderer::ScrollbarThumbRect(
                layout.track, tab.choices.size() * kRowHeight, Height(layout.list), tab.scroll);
            m_thumbOffset = Contains(thumb, x, y) ? y - thumb.top : Height(thumb) * 0.5f;
            m_drag = Drag::List;
            MoveScrollbar(layout, static_cast<float>(y));
        }
        else if (Contains(layout.list, x, y)) {
            m_focus = Focus::List;
            const auto row = static_cast<size_t>((y - layout.list.top + tab.scroll) / kRowHeight);
            if (row < tab.choices.size()) {
                tab.focusedRoad = row;
                if (Contains(RemoveButton(RoadRow(layout, row)), x, y))
                    return { Action::RemoveRoad, tab.choices[row].label };
                return Activate(m_focus, layout);
            }
        }
        return { Action::Redraw };
    }
    return Activate(m_focus, layout);
}

bool RoadDepictionsOverlay::PointerMove(int width, int height, int x, int y)
{
    if (m_drag == Drag::List) {
        const auto layout = Arrange(width, height);
        return layout.expanded && MoveScrollbar(layout, static_cast<float>(y));
    }
    if (m_drag != Drag::Panel)
        return false;
    const auto before = Arrange(width, height, true).panel;
    if (Width(before) <= 0.0f)
        return false;
    const float left = std::clamp(before.left + x - m_lastPointer.x, kMargin, width - kMargin - Width(before));
    const float top = std::clamp(before.top + y - m_lastPointer.y, kMargin, height - kMargin - Height(before));
    m_lastPointer = { x, y };
    m_x = left - PreferredLeft(width);
    m_y = top - PreferredTop(height);
    const bool moved = left != before.left || top != before.top;
    m_moved |= moved;
    return moved;
}

bool RoadDepictionsOverlay::EndPointer()
{
    m_drag = Drag::None;
    return std::exchange(m_moved, false);
}

bool RoadDepictionsOverlay::Scroll(int width, int height, int x, int y, short delta)
{
    const auto layout = Arrange(width, height);
    if (!layout.expanded || (!Contains(layout.list, x, y) && !Contains(layout.track, x, y)))
        return false;
    auto& scroll = ActiveTab().scroll;
    const float next = std::clamp(scroll - 3.0f * kRowHeight * delta / WHEEL_DELTA, 0.0f, MaxScroll(layout));
    const bool changed = scroll != next;
    scroll = next;
    return changed;
}

bool RoadDepictionsOverlay::InputFocused(int width, int height) const
{
    return m_focus == Focus::Input && Arrange(width, height, true).expanded;
}

bool RoadDepictionsOverlay::InsertText(std::wstring_view text)
{
    std::wstring clean;
    const size_t available = MaxInputLength - (m_selectAll ? 0 : m_input.size());
    clean.reserve(std::min(available, text.size()));
    for (wchar_t ch : text) {
        if (clean.size() >= available)
            break;
        if (ch == L'\r' || ch == L'\n' || ch == L'\t')
            clean.push_back(L',');
        else if (ch >= 32 && ch != 127)
            clean.push_back(ch);
    }
    if (clean.empty())
        return false;
    if (m_selectAll)
        ClearInput();
    m_input.insert(m_cursor, clean);
    m_cursor += clean.size();
    return true;
}

RoadDepictionsOverlay::Request RoadDepictionsOverlay::KeyDown(int width, int height, WPARAM key, bool shift, bool control)
{
    if (!m_visible)
        return {};
    if (key == VK_ESCAPE)
        return { Action::Close };
    const auto layout = Arrange(width, height);
    if (Width(layout.panel) <= 0.0f)
        return {};
    if (!layout.expanded && m_focus != Focus::Close)
        m_focus = layout.canExpand ? Focus::Collapse : Focus::Close;
    if (key == VK_TAB) {
        const int count = static_cast<int>(Focus::Count);
        do {
            m_focus = static_cast<Focus>((static_cast<int>(m_focus) + (shift ? count - 1 : 1)) % count);
        } while ((!layout.expanded && m_focus < Focus::Collapse) ||
            (m_focus == Focus::Collapse && !layout.canExpand));
        m_selectAll = false;
        if (m_focus == Focus::List)
            RevealFocusedRoad(layout);
        return { Action::Redraw };
    }
    if (key == VK_RETURN || (key == VK_SPACE && m_focus != Focus::Input))
        return Activate(m_focus, layout);

    if (m_focus == Focus::Input) {
        if (control && key == 'A') {
            m_selectAll = !m_input.empty();
            return { Action::Redraw };
        }
        if (key == VK_BACK || key == VK_DELETE) {
            if (m_selectAll) {
                ClearInput();
            }
            else if (key == VK_BACK && m_cursor > 0) {
                m_input.erase(--m_cursor, 1);
            }
            else if (key == VK_DELETE && m_cursor < m_input.size()) {
                m_input.erase(m_cursor, 1);
            }
            return { Action::Redraw };
        }
        switch (key) {
        case VK_HOME: m_cursor = 0; break;
        case VK_END: m_cursor = m_input.size(); break;
        case VK_LEFT: m_cursor = m_selectAll || m_cursor == 0 ? 0 : m_cursor - 1; break;
        case VK_RIGHT: m_cursor = m_selectAll ? m_input.size() : std::min(m_input.size(), m_cursor + 1); break;
        default: return {};
        }
        m_selectAll = false;
        return { Action::Redraw };
    }
    if ((m_focus == Focus::Tabs || m_focus == Focus::List) && (key == VK_LEFT || key == VK_RIGHT)) {
        m_tab = (m_tab + (key == VK_RIGHT ? 1 : TabCount - 1)) % TabCount;
        return { Action::Redraw };
    }
    if (m_focus == Focus::Tabs && key == VK_DOWN)
        return Activate(m_focus, layout);

    auto& tab = ActiveTab();
    if (m_focus != Focus::List || tab.choices.empty())
        return {};

    const size_t last = tab.choices.size() - 1;
    const bool hasFocus = tab.focusedRoad <= last;
    const size_t current = hasFocus ? tab.focusedRoad : 0;
    const auto page = std::max<size_t>(1, static_cast<size_t>(Height(layout.list) / kRowHeight));
    switch (key) {
    case VK_UP: tab.focusedRoad = current > 0 ? current - 1 : 0; break;
    case VK_DOWN: tab.focusedRoad = hasFocus ? std::min(last, current + 1) : 0; break;
    case VK_HOME: tab.focusedRoad = 0; break;
    case VK_END: tab.focusedRoad = last; break;
    case VK_PRIOR: tab.focusedRoad = current > page ? current - page : 0; break;
    case VK_NEXT: tab.focusedRoad = std::min(last, current + page); break;
    case VK_DELETE:
        return hasFocus ? Request{ Action::RemoveRoad, tab.choices[current].label } : Request{};
    default: return {};
    }
    RevealFocusedRoad(layout);
    return { Action::Redraw };
}

void RoadDepictionsOverlay::Draw(int width, int height, POINT hover, bool pressed, bool focused,
    bool roadLayerVisible, bool worldMap, ID2D1RenderTarget* target, MapOverlayUiRenderer& ui)
{
    const auto layout = Arrange(width, height);
    if (Width(layout.panel) <= 0.0f)
        return;
    const auto button = [&](const wchar_t* text, const D2D1_RECT_F& bounds, Focus focus, bool enabled = true) {
        const bool hot = Contains(bounds, hover.x, hover.y);
        const bool keyboard = focused && m_focus == focus;
        ui.DrawButton({ 0, text, bounds, enabled, hot || keyboard, hot && pressed });
    };

    ui.DrawGlassPanel(layout.panel, layout.expanded ? 12.0f : 10.0f);
    ui.DrawLabel(L"Road Depictions", ui.TitleFormat(), layout.title);
    button(L"X", layout.close, Focus::Close);
    button(layout.expanded ? L"<" : L">", layout.collapse, Focus::Collapse, layout.canExpand);
    if (!layout.expanded)
        return;

    constexpr std::array<const wchar_t*, TabCount> labels{ L"M", L"A", L"B", L"Misc" };
    for (size_t i = 0; i < TabCount; ++i) {
        const auto& bounds = layout.tabs[i];
        ui.DrawTab(labels[i], bounds, i == m_tab, Contains(bounds, hover.x, hover.y));
    }
    const auto& selected = layout.tabs[m_tab];
    ui.DrawSeparator(layout.tabs.front().left, selected.left, selected.bottom);
    ui.DrawSeparator(selected.right, layout.tabs.back().right, selected.bottom);

    ui.DrawLabel(!roadLayerVisible ? L"Road layer is off in the View menu."
        : worldMap ? L"Switch to UK to see ticked roads." : L"Tick the roads you want to show on the map.",
        ui.SmallFormat(), layout.help, ui.MutedTextBrush());

    const bool hasRoads = HasRoads();
    auto& tab = ActiveTab();
    tab.scroll = std::clamp(tab.scroll, 0.0f, MaxScroll(layout));
    if (tab.choices.empty()) {
        ui.DrawLabel(hasRoads ? L"No roads in this tab." : L"No roads added. Enter a road number below.",
            ui.BodyFormat(), layout.list, ui.MutedTextBrush());
    }
    else {
        target->PushAxisAlignedClip(layout.list, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        const bool hoverInList = Contains(layout.list, hover.x, hover.y);
        for (size_t i = static_cast<size_t>(tab.scroll / kRowHeight); i < tab.choices.size(); ++i) {
            const auto row = RoadRow(layout, i);
            if (row.top >= layout.list.bottom)
                break;
            const auto remove = RemoveButton(row);
            const bool removeHot = hoverInList && Contains(remove, hover.x, hover.y);
            const bool radioHot = (hoverInList && Contains(row, hover.x, hover.y) && !removeHot) ||
                (focused && m_focus == Focus::List && tab.focusedRoad == i);
            const auto radio = D2D1::RectF(row.left + 2.0f, row.top + 6.0f, remove.left - 6.0f, row.bottom - 5.0f);
            ui.DrawRadio({ 0, tab.choices[i].label, radio, tab.choices[i].visible, true, radioHot },
                MapOverlayUiRenderer::RadioMark::Tick);
            ui.DrawButton({ 0, L"Remove", remove, true, removeHot, removeHot && pressed });
        }
        target->PopAxisAlignedClip();
    }
    ui.DrawScrollbar(layout.track, tab.choices.size() * kRowHeight, Height(layout.list), tab.scroll);
    ui.DrawSeparator(layout.list.left, layout.track.right, layout.list.bottom + 4.0f);

    const bool inputFocused = focused && m_focus == Focus::Input;
    OverlayTextBox input;
    input.text = m_input;
    input.placeholder = L"M25, A1(M), A14...";
    input.bounds = layout.input;
    input.focused = inputFocused;
    input.singleLine = true;
    input.caret = inputFocused ? m_cursor : 0;
    input.selectAll = inputFocused && m_selectAll;
    ui.DrawTextBox(input);
    button(L"Add Road", layout.add, Focus::Add, CanAdd());
    button(L"Show All", layout.showAll, Focus::ShowAll, hasRoads);
    button(L"Hide All", layout.hideAll, Focus::HideAll, hasRoads);
}
