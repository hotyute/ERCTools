#pragma once

#include "../shared/incident_read_state.h"
#include <windows.h>
#include <algorithm>
#include <chrono>
#include <filesystem>
#include <fstream>
#include <mutex>
#include <vector>

// This store is private to the collaboration server. Callers must pass the
// authenticated database user ID, never an identity supplied in the request.
class IncidentReadStore
{
public:
    bool Sync(const std::filesystem::path& folder, const std::wstring& accountId,
        const nlohmann::json& incoming, nlohmann::json& response)
    {
        using namespace incident_reads;
        using nlohmann::json;
        if (accountId.empty() || accountId.find_first_not_of(L"0123456789") != std::wstring::npos)
            return false;

        const std::scoped_lock lock(m_mutex);
        const auto path = folder / (accountId + L".json");
        auto document = json::object();
        std::error_code fsError;
        const bool exists = std::filesystem::exists(path, fsError);
        if (fsError)
            return false;
        if (exists) {
            std::ifstream in(path, std::ios::binary);
            if (!in)
                return false;
            document = json::parse(in, nullptr, false);
            if (!document.is_object())
                return false;
        }

        const auto now = std::chrono::duration_cast<std::chrono::hours>(
            std::chrono::system_clock::now().time_since_epoch()).count();
        constexpr int64_t retentionHours = 30 * 24;
        bool changed = false;
        response = { { "tabs", json::object() } };
        for (const auto& feed : Feeds) {
            const auto* prior = FindFeed(document, feed);
            const auto* updates = FindFeed(incoming, feed);
            if (!prior && !updates)
                continue;

            auto records = prior ? *prior : json::object();
            for (auto it = records.begin(); it != records.end(); ) {
                const auto& record = *it;
                if (!record.is_array() || record.size() != 2 || !record[1].is_number_integer() ||
                    record[1].get<int64_t>() < now - retentionHours || !DecodeStatus(record[0])) {
                    it = records.erase(it);
                    changed = true;
                }
                else
                    ++it;
            }

            if (updates) {
                changed |= prior == nullptr;
                for (auto update = updates->begin(); update != updates->end(); ++update) {
                    const auto status = DecodeStatus(*update);
                    if (!status || !ValidKey(update.key()))
                        continue;
                    const auto old = records.find(update.key());
                    // A new PC can tentatively baseline a feed while offline.
                    // Don't treat a new item as read just because of that baseline.
                    const auto merged = old != records.end()
                        ? std::max(*DecodeStatus((*old)[0]), *status)
                        : prior && *status == Status::Baseline ? Status::Unread : *status;
                    const json entry = json::array({ static_cast<int>(merged), now });
                    if (old == records.end() || *old != entry) {
                        records[update.key()] = entry;
                        changed = true;
                    }
                }
            }

            if (records.size() > MaxKeysPerFeed) {
                // Keep this PC's active keys ahead of equally recent history.
                std::vector<std::pair<bool, int64_t>> ages;
                ages.reserve(records.size());
                for (auto it = records.begin(); it != records.end(); ++it)
                    ages.emplace_back(updates && updates->contains(it.key()), (*it)[1].get<int64_t>());
                const auto border = ages.begin() + (ages.size() - MaxKeysPerFeed);
                std::nth_element(ages.begin(), border, ages.end());
                size_t tiedToRemove = static_cast<size_t>(border - ages.begin()) -
                    std::count_if(ages.begin(), border, [&](const auto& age) { return age < *border; });
                for (auto it = records.begin(); it != records.end(); ) {
                    const auto age = std::make_pair(updates && updates->contains(it.key()), (*it)[1].get<int64_t>());
                    if (age < *border || (age == *border && tiedToRemove > 0)) {
                        if (age == *border)
                            --tiedToRemove;
                        it = records.erase(it);
                    }
                    else
                        ++it;
                }
                changed = true;
            }

            auto entries = json::object();
            for (auto it = records.begin(); it != records.end(); ++it)
                entries[it.key()] = (*it)[0];
            response["tabs"][feed.tab][feed.source] = std::move(entries);
            document["tabs"][feed.tab][feed.source] = std::move(records);
        }
        if (!changed)
            return true;

        std::filesystem::create_directories(folder, fsError);
        if (fsError)
            return false;
        auto temporary = path;
        temporary += L".tmp";
        std::ofstream out(temporary, std::ios::binary | std::ios::trunc);
        if (!out)
            return false;
        out << document.dump();
        out.close();
        if (out && MoveFileExW(temporary.c_str(), path.c_str(), MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH))
            return true;
        DeleteFileW(temporary.c_str());
        return false;
    }

private:
    std::mutex m_mutex;
};
