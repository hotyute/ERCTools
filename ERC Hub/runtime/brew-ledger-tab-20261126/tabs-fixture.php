<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
ob_start();
require $root . '/tests/brew-receipts-fixture.php';
ob_end_clean();
parse_str($argv[1] ?? '', $_GET);

function hub_avatar_text_colour(string $background): string { return '#17354A'; }
function hub_live_updates(): object {
    return new class {
        public function revision(string $module): int { return (int) ($GLOBALS['argv'][2] ?? 1); }
    };
}
function hub_portal_settings(): object {
    return new class {
        public function brewFundSettings(): array { return []; }
    };
}
function hub_colour_profiles(): object {
    return new class {
        public function siteProfile(string $profile): array {
            return ['colours' => ['green' => '#9EFFA9', 'yellow' => '#FFF694', 'red' => '#FFC6C2']];
        }
    };
}
function hub_brew_fund(): object {
    return new class {
        public function overview(array $user, ?string $period, ?string $activityPeriod): array
        {
            $fixture = $GLOBALS['brewFundData'];
            $activityPeriod ??= '2026-11';
            $month = new DateTimeImmutable($activityPeriod . '-01');
            $period ??= '2026-09';
            $trackerStart = new DateTimeImmutable($period . '-01');
            $nextActivity = $month->modify('+1 month')->format('Y-m');
            $previousActivity = $month->modify('-1 month')->format('Y-m');
            $entries = $fixture['entries'];
            $entries[0]['occurred_at'] = $activityPeriod . '-04T11:00:00Z';
            $entries[0]['description'] = 'Coffee in ' . $month->format('F');
            $periods = [];
            $cells = [];
            for ($offset = 0; $offset < 6; $offset++) {
                $current = $trackerStart->modify("+$offset months");
                $periods[] = ['value' => $current->format('Y-m'), 'date' => $current->format('Y-m-d'), 'label' => $current->format('M'), 'year' => $current->format('Y')];
                $cells[] = ['period' => $current->format('Y-m'), 'status' => 'paid', 'amount_due' => 3, 'amount_paid' => 3, 'remaining' => 0];
            }
            $inactive = ['id' => 2, 'display_name' => 'Former member', 'active' => false, 'monthly_due' => 3];
            return array_replace($fixture, [
                'entries' => $entries, 'periods' => $periods, 'period_start' => $period,
                'previous_period' => $trackerStart->modify('-6 months')->format('Y-m'),
                'next_period' => $trackerStart->modify('+6 months')->format('Y-m'),
                'activity_period' => $activityPeriod, 'activity_label' => $month->format('F Y'),
                'activity_short_label' => $month->format('M Y'), 'activity_is_current' => $activityPeriod === '2026-11',
                'previous_activity_period' => $previousActivity, 'next_activity_period' => $nextActivity,
                'tracker' => [['member' => $fixture['members'][0], 'cells' => $cells], ['member' => $inactive, 'cells' => $cells]],
                'members' => [...$fixture['members'], $inactive],
            ]);
        }
    };
}
function hub_render(string $view, array $data): never {
    extract($data, EXTR_SKIP);
    ob_start();
    require dirname(__DIR__, 2) . '/views/' . $view . '.php';
    $markup = str_replace('data-live-module="brew-fund"', 'data-live-module="brew-fund" data-live-local="1"', ob_get_clean());
    echo <<<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"><title>Brew Fund</title>
<link rel="stylesheet" href="/assets/app.css"><script src="/assets/app.js" defer></script>
<script src="/assets/live-module.js" defer></script><script src="/assets/brew-fund.js" defer></script></head>
<body data-notifications-live="0" data-session-idle-minutes="0">
HTML;
    echo $markup, '</body></html>';
    exit;
}
$index = file_get_contents($root . '/public/index.php');
$start = strpos($index, "if (\$path === '/tools/brew-fund') {");
$end = strpos($index, "    if (\$path === '/tools/dossier'", $start);
if ($start === false || $end === false) throw new RuntimeException('Brew Fund page routing not found');
$path = '/tools/brew-fund';
$common = [];
eval(substr($index, $start, $end - $start));
