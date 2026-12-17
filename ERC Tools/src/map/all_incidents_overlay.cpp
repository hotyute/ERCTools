#include "map/all_incidents_overlay.h"
#include "core/util.h"
#include <string_view>

namespace
{
constexpr float kMargin = 12.0f;
constexpr float kHeaderHeight = 46.0f;
constexpr float kCollapsedWidth = 182.0f;
constexpr float kRowPitch = 47.0f;
constexpr float kRowGap = 4.0f;
constexpr float kTabHeight = 42.0f;
constexpr float kTabGap = 6.0f;
constexpr std::array<const wchar_t*, AllIncidentsOverlay::TabCount> kTabLabels{
    L"Road Incidents", L"Earthquakes", L"Weather Systems", L"Weather Warnings", L"Floods"
};
constexpr std::array<const char*, AllIncidentsOverlay::TabCount> kTabKeys{
    "roads", "earthquakes", "weather_systems", "weather_warnings", "floods"
};
using ReadStatus = incident_reads::Status;

template<typename Fn>
void VisitReadFeeds(const json& document, const char* section, Fn&& visit)
{
    for (const auto& feed : incident_reads::Feeds) {
        if (const auto* entries = incident_reads::FindFeed(document, feed, section)) {
            const auto tab = std::find(kTabKeys.begin(), kTabKeys.end(), std::string_view(feed.tab));
            visit(static_cast<size_t>(tab - kTabKeys.begin()), feed.source, *entries);
        }
    }
}
constexpr std::array<float, AllIncidentsOverlay::TabCount> kSingleRowTabWidthFactors{
    1.0f, 0.94f, 1.09f, 1.15f, 0.82f
};

float Height(const D2D1_RECT_F& rect) { return rect.bottom - rect.top; }
float Width(const D2D1_RECT_F& rect) { return rect.right - rect.left; }

bool Contains(const D2D1_RECT_F& rect, int x, int y)
{
    return x >= rect.left && x < rect.right && y >= rect.top && y < rect.bottom;
}

float PreferredTop(int height)
{
    return kMargin + std::min(52.0f, std::max(0.0f, (height - 330.0f) * 0.16f));
}
}

bool AllIncidentsOverlay::Show()
{
    const bool changed = !m_visible || m_collapsed;
    m_visible = true;
    m_collapsed = false;
    return changed;
}

void AllIncidentsOverlay::Hide()
{
    m_visible = false;
    EndPointer();
}

AllIncidentsOverlay::LayoutState AllIncidentsOverlay::SavedLayout() const
{
    return { m_visible, m_collapsed, static_cast<AllIncidentsTab>(m_tab) };
}

void AllIncidentsOverlay::RestoreLayout(const LayoutState& state)
{
    EndPointer();
    m_visible = state.visible;
    m_collapsed = state.collapsed;
    const auto tab = static_cast<size_t>(state.tab);
    m_tab = tab < TabCount ? tab : static_cast<size_t>(AllIncidentsTab::Roads);
    m_detailsWidth = -1.0f;
}

void AllIncidentsOverlay::RestoreReadState(const json& document, bool syncEnabled)
{
    m_syncReadState = syncEnabled;
    VisitReadFeeds(document, "tabs", [&](size_t tab, const char* source, const json& entries) {
        auto& feed = m_tabs[tab].feeds[source];
        for (auto item = entries.begin(); item != entries.end(); ++item) {
            const auto status = incident_reads::DecodeStatus(*item);
            auto key = Utf8ToWide(item.key());
            if (status && !key.empty()) {
                feed.currentKeys.insert(key);
                feed.known.emplace(std::move(key), *status);
            }
        }
    });
    if (syncEnabled) {
        VisitReadFeeds(document, "pendingReads", [&](size_t tab, const char* source, const json& entries) {
            auto& feed = m_tabs[tab].feeds[source];
            for (auto item = entries.begin(); item != entries.end(); ++item) {
                if (!incident_reads::ValidKey(item.key()))
                    continue;
                auto key = Utf8ToWide(item.key());
                feed.known[key] = ReadStatus::Read;
                feed.pendingReads.insert(std::move(key));
            }
        });
    }
    for (auto& tab : m_tabs)
        UpdateUnreadKeys(tab);
}

json AllIncidentsOverlay::ReadStateDocument(bool forSync) const
{
    json result{ { "tabs", json::object() } };
    for (size_t i = 0; i < TabCount; ++i) {
        for (const auto& [source, feed] : m_tabs[i].feeds) {
            json entries = json::object();
            for (const auto& key : feed.currentKeys) {
                auto id = WideToUtf8(key);
                if (!forSync || incident_reads::ValidKey(id))
                    entries[std::move(id)] = static_cast<int>(feed.known.at(key));
            }
            if (!feed.pendingReads.empty()) {
                auto& reads = forSync ? entries : result["pendingReads"][kTabKeys[i]][source];
                for (const auto& key : feed.pendingReads)
                    reads[WideToUtf8(key)] = static_cast<int>(ReadStatus::Read);
            }
            // An empty, successful feed is also a baseline: the next incident is new.
            result["tabs"][kTabKeys[i]][source] = std::move(entries);
        }
    }
    return result;
}

bool AllIncidentsOverlay::MergeRemoteReadState(const json& document)
{
    bool changed = false;
    VisitReadFeeds(document, "tabs", [&](size_t tab, const char* source, const json& entries) {
        auto& state = m_tabs[tab];
        auto [position, first] = state.feeds.try_emplace(source);
        auto& feed = position->second;
        bool feedChanged = first;
        for (auto item = entries.begin(); item != entries.end(); ++item) {
            const auto status = incident_reads::DecodeStatus(*item);
            auto key = Utf8ToWide(item.key());
            if (!status || key.empty())
                continue;
            auto [known, inserted] = feed.known.try_emplace(key, *status);
            if (!inserted && known->second < *status) {
                known->second = *status;
                feedChanged |= feed.currentKeys.contains(key);
            }
            if (*status == ReadStatus::Read)
                feedChanged |= feed.pendingReads.erase(key) != 0;
        }
        if (feedChanged)
            UpdateUnreadKeys(state);
        changed |= feedChanged;
    });
    return changed;
}

bool AllIncidentsOverlay::SetIncidentSnapshot(
    AllIncidentsTab tab, const std::string& source, std::unordered_set<std::wstring> keys)
{
    const size_t index = static_cast<size_t>(tab);
    if (index >= TabCount || source.empty())
        return false;

    auto& state = m_tabs[index];
    auto [it, firstSnapshot] = state.feeds.try_emplace(source);
    auto& feed = it->second;
    keys.erase(L"");
    if (!firstSnapshot && keys == feed.currentKeys)
        return false;
    for (const auto& key : keys)
        feed.known.try_emplace(key, firstSnapshot ? ReadStatus::Baseline : ReadStatus::Unread);
    feed.currentKeys = std::move(keys);
    UpdateUnreadKeys(state);
    return true;
}

void AllIncidentsOverlay::UpdateUnreadKeys(TabState& state)
{
    state.unreadKeys.clear();
    for (const auto& [source, feed] : state.feeds) {
        for (const auto& key : feed.currentKeys) {
            if (feed.known.at(key) == ReadStatus::Unread)
                state.unreadKeys.insert(key);
        }
    }
    UpdateVisibleUnread(state);
}

void AllIncidentsOverlay::UpdateVisibleUnread(TabState& state)
{
    if (state.unreadKeys.empty()) {
        state.visibleUnread = 0;
        return;
    }

    std::unordered_set<std::wstring_view> visible;
    for (const auto& row : state.rows) {
        const auto& key = row.UnreadKey();
        if (state.unreadKeys.contains(key))
            visible.insert(key);
    }
    state.visibleUnread = visible.size();
}

size_t AllIncidentsOverlay::UnreadCount() const
{
    size_t total = 0;
    for (const auto& tab : m_tabs)
        total += tab.visibleUnread;
    return total;
}

float AllIncidentsOverlay::CollapsedWidth() const
{
    const size_t unread = UnreadCount();
    if (unread == 0)
        return kCollapsedWidth;

    float width = kCollapsedWidth + 22.0f;
    for (size_t digits = unread; digits > 0; digits /= 10)
        width += 10.0f;
    return width;
}

void AllIncidentsOverlay::SetRows(AllIncidentsTab tab, std::vector<AllIncidentsRow> rows)
{
    const size_t index = static_cast<size_t>(tab);
    if (index >= TabCount)
        return;
    auto& state = m_tabs[index];
    const bool hadSelection = state.selected < state.rows.size();
    const size_t previousIndex = state.selected;
    state.selected = NoRow;
    if (hadSelection) {
        const auto& id = state.rows[previousIndex].id;
        if (previousIndex < rows.size() && rows[previousIndex].id == id)
            state.selected = previousIndex;
        else if (const auto it = std::find_if(rows.begin(), rows.end(),
                     [&id](const AllIncidentsRow& row) { return row.id == id; }); it != rows.end())
            state.selected = static_cast<size_t>(it - rows.begin());
    }
    if (state.selected == NoRow)
        state.detailsScroll = 0.0f;
    state.rows = std::move(rows);
    UpdateVisibleUnread(state);
    if (index == m_tab)
        m_detailsWidth = -1.0f;
}

bool AllIncidentsOverlay::ClearSelections()
{
    bool changed = false;
    for (auto& tab : m_tabs) {
        changed |= tab.selected != NoRow;
        tab.selected = NoRow;
        tab.detailsScroll = 0.0f;
    }
    if (changed)
        m_detailsWidth = -1.0f;
    return changed;
}

void AllIncidentsOverlay::SetPosition(float x, float y)
{
    m_x = std::isfinite(x) ? x : 0.0f;
    m_y = std::isfinite(y) ? y : 0.0f;
}

AllIncidentsOverlay::Layout AllIncidentsOverlay::Arrange(int width, int height, bool boundsOnly) const
{
    Layout layout;
    if (!m_visible || width < 206 || height < 70)
        return layout;

    const float expandedWidth = std::min(width - 2.0f * kMargin,
        std::clamp(width * 0.45f, 406.0f, 568.0f));
    const size_t columns = expandedWidth >= 548.0f ? TabCount : (expandedWidth >= 358.0f ? 3u : 2u);
    const size_t tabRows = (TabCount + columns - 1) / columns;
    const float desiredHeight = std::clamp(height * 0.70f, 340.0f, 610.0f);
    const float reserve = width - expandedWidth < 180.0f ? 80.0f : 2.0f * kMargin;
    const float expandedHeight = std::min(height - reserve, desiredHeight);
    const float tabsHeight = kTabHeight * tabRows + kTabGap * (tabRows - 1);
    layout.canExpand = expandedWidth >= 250.0f &&
        expandedHeight >= kHeaderHeight + tabsHeight + 115.0f;
    layout.expanded = layout.canExpand && !m_collapsed;

    // Reserve a strip of map even at the smallest sizes that can show the panel.
    const float panelW = layout.expanded ? expandedWidth : std::min(CollapsedWidth(), width - 2.0f * kMargin);
    const float panelH = layout.expanded ? expandedHeight : kHeaderHeight;
    const float right = std::clamp(width - kMargin + m_x, kMargin + panelW, width - kMargin);
    const float top = std::clamp(PreferredTop(height) + m_y, kMargin, height - kMargin - panelH);
    layout.panel = D2D1::RectF(right - panelW, top, right, top + panelH);
    if (boundsOnly)
        return layout;

    const float left = layout.panel.left + kMargin;
    const float btnRight = right - 9.0f;
    layout.close = D2D1::RectF(btnRight - 26.0f, top + 9.0f, btnRight, top + 37.0f);
    layout.toggle = D2D1::RectF(layout.close.left - 32.0f, layout.close.top, layout.close.left - 6.0f, layout.close.bottom);
    if (layout.expanded)
        layout.refresh = D2D1::RectF(layout.toggle.left - 72.0f, layout.close.top, layout.toggle.left - 6.0f, layout.close.bottom);
    layout.title = D2D1::RectF(left, top + 11.0f,
        (layout.expanded ? layout.refresh.left : layout.toggle.left) - 5.0f, top + 37.0f);

    if (!layout.expanded)
        return layout;

    const float tabTop = top + kHeaderHeight;
    for (size_t i = 0; i < TabCount; ++i) {
        const size_t row = i / columns;
        const size_t column = i % columns;
        const size_t rowSize = std::min(columns, TabCount - row * columns);
        float tabWidth = (panelW - 2.0f * kMargin - kTabGap * (rowSize - 1)) / rowSize;
        if (rowSize == TabCount)
            tabWidth *= kSingleRowTabWidthFactors[i];
        const float x = column == 0 ? left : layout.tabs[i - 1].right + kTabGap;
        const float y = tabTop + row * (kTabHeight + kTabGap);
        layout.tabs[i] = D2D1::RectF(x, y, x + tabWidth, y + kTabHeight);
    }

    const float listTop = tabTop + tabsHeight + 8.0f;
    const float bodyBottom = layout.panel.bottom - kMargin;
    const float detailsH = std::clamp((bodyBottom - listTop) * 0.35f, 45.0f, 156.0f);
    const float detailsTop = bodyBottom - detailsH;
    const float textRight = right - 25.0f;
    layout.list = D2D1::RectF(left, listTop, textRight, detailsTop - 26.0f);
    layout.listTrack = D2D1::RectF(textRight + 4.0f, listTop, right - 11.0f, layout.list.bottom);
    layout.detailsTitle = D2D1::RectF(left + 3.0f, detailsTop - 20.0f, textRight, detailsTop);
    layout.details = D2D1::RectF(left + 3.0f, detailsTop, textRight, bodyBottom);
    layout.detailsTrack = D2D1::RectF(textRight + 4.0f, detailsTop, right - 11.0f, bodyBottom);
    return layout;
}

D2D1_RECT_F AllIncidentsOverlay::Bounds(int width, int height) const
{
    return Arrange(width, height, true).panel;
}

bool AllIncidentsOverlay::HitTest(int width, int height, int x, int y) const
{
    return m_visible && Contains(Bounds(width, height), x, y);
}

size_t AllIncidentsOverlay::RowAtPoint(const Layout& layout, int x, int y) const
{
    if (!layout.expanded || !Contains(layout.list, x, y))
        return NoRow;

    const auto& state = ActiveTab();
    const ScrollRange range{ layout.list, layout.listTrack, state.rows.size() * kRowPitch };
    const float contentY = y - layout.list.top + std::clamp(state.listScroll, 0.0f, range.Maximum());
    const auto row = static_cast<size_t>(contentY / kRowPitch);
    return row < state.rows.size() && contentY - row * kRowPitch < kRowPitch - kRowGap ? row : NoRow;
}

AllIncidentsOverlay::RowTarget AllIncidentsOverlay::HitTestRow(int width, int height, int x, int y) const
{
    const auto row = RowAtPoint(Arrange(width, height), x, y);
    if (row == NoRow)
        return {};
    const auto& state = ActiveTab();
    const auto& item = state.rows[row];
    const auto& key = item.UnreadKey();
    return { static_cast<AllIncidentsTab>(m_tab), item.id, item.excluded,
        state.unreadKeys.contains(key) ? key : std::wstring{} };
}

AllIncidentsOverlay::Request AllIncidentsOverlay::MarkUnreadAsRead(AllIncidentsTab tab, const std::wstring& key)
{
    const size_t index = static_cast<size_t>(tab);
    // A sync or feed refresh may have already cleared the unread state
    // while the menu was open. Never apply the action to a different row.
    if (index >= TabCount || !m_tabs[index].unreadKeys.contains(key))
        return {};
    return { Action::Redraw, tab, {}, MarkRead(m_tabs[index], key) };
}

float AllIncidentsOverlay::ScrollRange::Maximum() const
{
    return std::max(0.0f, content - Height(viewport));
}

float AllIncidentsOverlay::DetailsHeight(float width, MapOverlayUiRenderer& ui)
{
    const auto& state = ActiveTab();
    if (state.selected >= state.rows.size() || !ui.BodyFormat())
        return 0.0f;
    if (m_detailsWidth != width) {
        m_detailsHeight = ui.MeasureTextHeight(state.rows[state.selected].details, ui.BodyFormat(), width) + 3.0f;
        m_detailsWidth = width;
    }
    return m_detailsHeight;
}

AllIncidentsOverlay::ScrollRange AllIncidentsOverlay::GetScrollRange(
    const Layout& layout, Drag kind, MapOverlayUiRenderer& ui)
{
    if (kind == Drag::Details)
        return { layout.details, layout.detailsTrack, DetailsHeight(Width(layout.details), ui) };
    return { layout.list, layout.listTrack, ActiveTab().rows.size() * kRowPitch };
}

float& AllIncidentsOverlay::ScrollOffset(Drag kind)
{
    return kind == Drag::Details ? ActiveTab().detailsScroll : ActiveTab().listScroll;
}

bool AllIncidentsOverlay::MoveScrollbar(const ScrollRange& range, float y, float& offset) const
{
    if (range.Maximum() <= 0.0f)
        return false;
    const auto thumb = MapOverlayUiRenderer::ScrollbarThumbRect(
        range.track, range.content, Height(range.viewport), offset);
    const float travel = Height(range.track) - Height(thumb);
    if (travel <= 0.0f)
        return false;
    offset = std::clamp((y - range.track.top - m_thumbOffset) / travel, 0.0f, 1.0f) * range.Maximum();
    return true;
}

bool AllIncidentsOverlay::MarkRead(TabState& state, const std::wstring& key)
{
    bool readStateChanged = state.unreadKeys.erase(key) != 0;
    if (readStateChanged)
        UpdateVisibleUnread(state);
    for (auto& [source, feed] : state.feeds) {
        const auto entry = feed.known.find(key);
        if (entry != feed.known.end() && entry->second != ReadStatus::Read) {
            entry->second = ReadStatus::Read;
            if (m_syncReadState && incident_reads::ValidKey(WideToUtf8(key)))
                feed.pendingReads.insert(key);
            readStateChanged = true;
        }
    }
    return readStateChanged;
}

AllIncidentsOverlay::Request AllIncidentsOverlay::SelectRow(size_t row, const Layout& layout)
{
    auto& state = ActiveTab();
    if (row >= state.rows.size())
        return {};

    const auto& item = state.rows[row];
    const bool readStateChanged = MarkRead(state, item.UnreadKey());
    if (state.selected != row) {
        state.selected = row;
        state.detailsScroll = 0.0f;
        m_detailsWidth = -1.0f;
    }
    state.listScroll = std::clamp(state.listScroll, 0.0f,
        ScrollRange{ layout.list, layout.listTrack, state.rows.size() * kRowPitch }.Maximum());
    const float top = row * kRowPitch;
    const float visible = Height(layout.list);
    if (top < state.listScroll)
        state.listScroll = top;
    else if (top + kRowPitch - kRowGap > state.listScroll + visible)
        state.listScroll = top + kRowPitch - kRowGap - visible;
    return { Action::Select, static_cast<AllIncidentsTab>(m_tab), item.id, readStateChanged };
}

AllIncidentsOverlay::Request AllIncidentsOverlay::PointerDown(
    int width, int height, int x, int y, MapOverlayUiRenderer& ui)
{
    const auto layout = Arrange(width, height);
    if (!Contains(layout.panel, x, y))
        return {};
    if (Contains(layout.close, x, y))
        return { Action::Close };
    if (Contains(layout.toggle, x, y)) {
        if (layout.canExpand) {
            m_collapsed = !m_collapsed;
            return { Action::LayoutChanged };
        }
        return { Action::Redraw };
    }
    if (y < layout.panel.top + kHeaderHeight && !Contains(layout.refresh, x, y)) {
        m_drag = Drag::Panel;
        m_lastPointer = { x, y };
        return { Action::Redraw };
    }
    if (!layout.expanded)
        return {};
    if (Contains(layout.refresh, x, y))
        return { Action::Refresh, static_cast<AllIncidentsTab>(m_tab) };
    for (size_t i = 0; i < TabCount; ++i) {
        if (Contains(layout.tabs[i], x, y)) {
            if (m_tab != i) {
                m_tab = i;
                m_detailsWidth = -1.0f;
                return { Action::LayoutChanged };
            }
            return { Action::Redraw };
        }
    }
    for (Drag kind : { Drag::List, Drag::Details }) {
        const auto& track = kind == Drag::Details ? layout.detailsTrack : layout.listTrack;
        if (!Contains(track, x, y))
            continue;
        const auto range = GetScrollRange(layout, kind, ui);
        if (range.Maximum() <= 0.0f)
            continue;
        auto& offset = ScrollOffset(kind);
        const auto thumb = MapOverlayUiRenderer::ScrollbarThumbRect(
            range.track, range.content, Height(range.viewport), offset);
        m_drag = kind;
        m_thumbOffset = Contains(thumb, x, y) ? y - thumb.top : Height(thumb) * 0.5f;
        MoveScrollbar(range, static_cast<float>(y), offset);
        return { Action::Redraw };
    }
    return SelectRow(RowAtPoint(layout, x, y), layout);
}

bool AllIncidentsOverlay::PointerMove(int width, int height, int x, int y, MapOverlayUiRenderer& ui)
{
    if (m_drag == Drag::Panel) {
        const int dx = x - m_lastPointer.x;
        const int dy = y - m_lastPointer.y;
        if (dx == 0 && dy == 0)
            return false;
        const auto before = Bounds(width, height);
        if (Width(before) <= 0.0f)
            return false;
        const float defaultRight = width - kMargin;
        const float defaultTop = PreferredTop(height);
        const float right = std::clamp(before.right + dx, Width(before) + kMargin, defaultRight);
        const float top = std::clamp(before.top + dy, kMargin, height - kMargin - Height(before));
        m_x = right - defaultRight;
        m_y = top - defaultTop;
        m_lastPointer = { x, y };
        const bool moved = right != before.right || top != before.top;
        m_moved |= moved;
        return moved;
    }
    if (m_drag == Drag::None)
        return false;
    const auto layout = Arrange(width, height);
    return layout.expanded &&
        MoveScrollbar(GetScrollRange(layout, m_drag, ui), static_cast<float>(y), ScrollOffset(m_drag));
}

bool AllIncidentsOverlay::EndPointer()
{
    m_drag = Drag::None;
    return std::exchange(m_moved, false);
}

bool AllIncidentsOverlay::Scroll(int width, int height, int x, int y, short delta, MapOverlayUiRenderer& ui)
{
    const auto layout = Arrange(width, height);
    if (!layout.expanded)
        return false;
    for (Drag kind : { Drag::List, Drag::Details }) {
        const auto& viewport = kind == Drag::Details ? layout.details : layout.list;
        const auto& track = kind == Drag::Details ? layout.detailsTrack : layout.listTrack;
        if (!Contains(viewport, x, y) && !Contains(track, x, y))
            continue;
        const auto range = GetScrollRange(layout, kind, ui);
        auto& offset = ScrollOffset(kind);
        const float step = kind == Drag::Details ? 60.0f : 2.0f * kRowPitch;
        offset = std::clamp(offset - step * delta / WHEEL_DELTA, 0.0f, range.Maximum());
        return true;
    }
    return false;
}

AllIncidentsOverlay::Request AllIncidentsOverlay::KeyDown(int width, int height, WPARAM key)
{
    if (!m_visible)
        return {};
    if (key == VK_ESCAPE)
        return { Action::Close };
    const auto layout = Arrange(width, height);
    if (!layout.expanded)
        return {};
    if (key == VK_F5)
        return { Action::Refresh, static_cast<AllIncidentsTab>(m_tab) };
    if (key == VK_LEFT || key == VK_RIGHT) {
        m_tab = (m_tab + (key == VK_RIGHT ? 1 : TabCount - 1)) % TabCount;
        m_detailsWidth = -1.0f;
        return { Action::LayoutChanged };
    }
    const auto& state = ActiveTab();
    if (state.rows.empty())
        return {};
    const size_t last = state.rows.size() - 1;
    const bool hasSelection = state.selected <= last;
    const size_t current = hasSelection ? state.selected : 0;
    const auto page = std::max<size_t>(1, static_cast<size_t>(Height(layout.list) / kRowPitch));
    switch (key) {
    case VK_UP: return SelectRow(current == 0 ? 0 : current - 1, layout);
    case VK_DOWN: return SelectRow(hasSelection ? std::min(last, current + 1) : 0, layout);
    case VK_PRIOR: return SelectRow(current > page ? current - page : 0, layout);
    case VK_NEXT: return SelectRow(std::min(last, current + page), layout);
    case VK_HOME: return SelectRow(0, layout);
    case VK_END: return SelectRow(last, layout);
    case VK_RETURN: return SelectRow(current, layout);
    default: return {};
    }
}

void AllIncidentsOverlay::Draw(int width, int height, POINT hover, bool pressed,
    ID2D1RenderTarget* target, MapOverlayUiRenderer& ui, const SeverityBrushes& severityBrushes)
{
    const auto layout = Arrange(width, height);
    if (Width(layout.panel) <= 0.0f)
        return;
    const auto button = [&](std::wstring text, const D2D1_RECT_F& bounds, bool enabled = true) {
        OverlayButton b;
        b.text = std::move(text);
        b.bounds = bounds;
        b.enabled = enabled;
        const bool hovered = Contains(bounds, hover.x, hover.y);
        b.hot = hovered;
        b.pressed = hovered && pressed;
        ui.DrawButton(b);
    };
    const auto unreadDot = [&](float x, float y) {
        if (auto* brush = ui.AccentBrush())
            target->FillEllipse(D2D1::Ellipse(D2D1::Point2F(x, y), 3.0f, 3.0f), brush);
    };

    ui.DrawGlassPanel(layout.panel, layout.expanded ? 12.0f : 10.0f);
    std::wstring title = L"All Incidents";
    const size_t unread = layout.expanded ? 0 : UnreadCount();
    if (unread > 0)
        title += L" (" + std::to_wstring(unread) + L")";
    auto* titleFormat = unread > 0 && Width(layout.panel) < CollapsedWidth()
        ? ui.ControlFormat() : ui.TitleFormat();
    ui.DrawLabel(title, titleFormat, layout.title);
    button(L"X", layout.close);
    button(layout.expanded ? L">" : L"<", layout.toggle, layout.canExpand);
    if (!layout.expanded)
        return;
    button(L"Refresh", layout.refresh);
    const auto& selectedTab = layout.tabs[m_tab];
    const float stripLeft = layout.tabs.front().left;
    const float stripRight = layout.panel.right - kMargin;
    for (size_t i = 0; i < TabCount; ++i) {
        const auto& tab = layout.tabs[i];
        ui.DrawTab(std::wstring(kTabLabels[i]) + L"\n" + std::to_wstring(m_tabs[i].rows.size()),
            tab, i == m_tab, Contains(tab, hover.x, hover.y));
        if (m_tabs[i].visibleUnread > 0)
            unreadDot(tab.right - 10.0f, tab.bottom - 10.5f);

        if (i + 1 < TabCount && layout.tabs[i + 1].bottom == tab.bottom)
            continue;
        if (tab.bottom == selectedTab.bottom) {
            ui.DrawSeparator(stripLeft, selectedTab.left, tab.bottom);
            ui.DrawSeparator(selectedTab.right, stripRight, tab.bottom);
        }
        else {
            ui.DrawSeparator(stripLeft, stripRight, tab.bottom);
        }
    }

    auto& state = ActiveTab();
    const auto listRange = GetScrollRange(layout, Drag::List, ui);
    state.listScroll = std::clamp(state.listScroll, 0.0f, listRange.Maximum());
    if (state.rows.empty()) {
        ui.DrawLabel(L"No incidents match the current filters.", ui.BodyFormat(),
            D2D1::RectF(layout.list.left + 5.0f, layout.list.top + 10.0f, layout.list.right, layout.list.bottom),
            ui.MutedTextBrush());
    }
    else {
        target->PushAxisAlignedClip(layout.list, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
        const size_t first = static_cast<size_t>(state.listScroll / kRowPitch);
        const bool hoverInList = Contains(layout.list, hover.x, hover.y);
        for (size_t i = first; i < state.rows.size(); ++i) {
            const float y = layout.list.top + i * kRowPitch - state.listScroll;
            if (y >= layout.list.bottom)
                break;
            const auto rowRect = D2D1::RectF(layout.list.left, y, layout.list.right, y + kRowPitch - kRowGap);
            OverlayButton row;
            row.bounds = rowRect;
            row.hot = i == state.selected || (hoverInList && Contains(rowRect, hover.x, hover.y));
            ui.DrawButton(row);
            const auto& item = state.rows[i];
            const float textLeft = rowRect.left + 16.0f;
            if (state.visibleUnread > 0 && state.unreadKeys.contains(item.UnreadKey()))
                unreadDot(rowRect.left + 8.0f, y + 13.0f);
            ui.DrawLabel(item.title, ui.BodyFormat(),
                D2D1::RectF(textLeft, y + 4.0f, rowRect.right - 8.0f, y + 22.0f));
            auto subtitleRect = D2D1::RectF(textLeft, y + 23.0f, rowRect.right - 8.0f, y + 40.0f);
            if (!item.roadSeverity.empty()) {
                // The row already has the canonical severity label from the feed.
                ID2D1Brush* brush = severityBrushes.unknown;
                if (item.roadSeverity == L"Severe")
                    brush = severityBrushes.severe;
                else if (item.roadSeverity == L"Moderate")
                    brush = severityBrushes.moderate;
                else if (item.roadSeverity == L"Minor")
                    brush = severityBrushes.minor;

                auto severityRect = subtitleRect;
                severityRect.right = std::min(severityRect.right, severityRect.left + 60.0f);
                ui.DrawLabel(item.roadSeverity, ui.SmallFormat(), severityRect, brush);
                subtitleRect.left = severityRect.right;
            }
            ui.DrawLabel(item.subtitle, ui.SmallFormat(), subtitleRect, ui.MutedTextBrush());
        }
        target->PopAxisAlignedClip();
    }
    ui.DrawScrollbar(listRange.track, listRange.content, Height(listRange.viewport), state.listScroll);

    ui.DrawSeparator(layout.list.left, layout.list.right, layout.list.bottom + 2.0f);
    ui.DrawLabel(L"Incident details", ui.ControlFormat(), layout.detailsTitle, ui.MutedTextBrush());
    if (state.selected >= state.rows.size()) {
        ui.DrawLabel(L"Select an incident to see its details and location.", ui.BodyFormat(),
            layout.details, ui.MutedTextBrush());
        return;
    }
    const auto detailsRange = GetScrollRange(layout, Drag::Details, ui);
    state.detailsScroll = std::clamp(state.detailsScroll, 0.0f, detailsRange.Maximum());
    auto textRect = layout.details;
    textRect.top -= state.detailsScroll;
    textRect.bottom = textRect.top + std::max(Height(layout.details), detailsRange.content);
    target->PushAxisAlignedClip(layout.details, D2D1_ANTIALIAS_MODE_PER_PRIMITIVE);
    ui.DrawLabel(state.rows[state.selected].details, ui.BodyFormat(), textRect);
    target->PopAxisAlignedClip();
    ui.DrawScrollbar(detailsRange.track, detailsRange.content, Height(detailsRange.viewport), state.detailsScroll);
}
