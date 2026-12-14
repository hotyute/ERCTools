#pragma once

#include <algorithm>
#include <cstdint>

namespace map_overlay_animation
{
inline float Ease(float fraction)
{
    const float t = std::clamp(fraction, 0.0f, 1.0f);
    return t * t * (3.0f - 2.0f * t);
}

class Transition
{
public:
    void Start(float current, float target, uint64_t now)
    {
        m_start = current;
        m_target = std::clamp(target, 0.0f, 1.0f);
        m_startedAt = now;
        m_running = true;
    }

    bool Advance(float& value, uint64_t now, uint64_t duration)
    {
        if (!m_running)
            return false;
        const auto elapsed = now - m_startedAt;
        m_running = elapsed < duration;
        value = m_running
            ? m_start + (m_target - m_start) * Ease(static_cast<float>(elapsed) / static_cast<float>(duration))
            : m_target;
        return m_running;
    }

    void Stop() { m_running = false; }

private:
    uint64_t m_startedAt = 0;
    float m_start = 0.0f;
    float m_target = 0.0f;
    bool m_running = false;
};

// A finite, gently pulsing accent and an initial eased nudge. It is sampled
// by the common overlay scheduler; owners decide how to draw the steady state.
class Attention
{
public:
    struct Sample
    {
        float pulse = 0.0f;
        float nudge = 0.0f;
    };

    void Start(uint64_t now, bool animate = true)
    {
        m_startedAt = now;
        m_running = animate;
    }
    void Stop() { m_running = false; }
    bool Active(uint64_t now) const { return m_running && now - m_startedAt < 4500; }

    Sample At(uint64_t now) const
    {
        if (!Active(now))
            return {};
        const auto elapsed = now - m_startedAt;
        constexpr uint64_t pulsePeriod = 1500;
        constexpr uint64_t nudgeDuration = 700;
        return {
            Crest(static_cast<float>(elapsed % pulsePeriod) / static_cast<float>(pulsePeriod)),
            elapsed < nudgeDuration ? Crest(static_cast<float>(elapsed) / static_cast<float>(nudgeDuration)) : 0.0f
        };
    }

private:
    static float Crest(float phase)
    {
        return Ease(phase < 0.5f ? 2.0f * phase : 2.0f * (1.0f - phase));
    }

    uint64_t m_startedAt = 0;
    bool m_running = false;
};
}
