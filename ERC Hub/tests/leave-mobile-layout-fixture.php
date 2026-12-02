<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
$user = ['id'=>1,'position'=>'ERC'];
$days = [];
foreach (range(0,13) as $offset) {
    $date = (new DateTimeImmutable('2026-10-26'))->modify('+' . $offset . ' days');
    $days[] = ['date'=>$date->format('Y-m-d'),'weekday'=>strtoupper($date->format('D')),'day_number'=>$date->format('j'),
        'month'=>strtoupper($date->format('M')),'block_number'=>1,'starts_block'=>$offset===0,'is_requested_leave_day'=>true,
        'days_on_duty'=>1,'nights_on_duty'=>1,'bank_holiday_title'=>$offset===0?'Bank Holiday Test':'',
        'shift'=>['code'=>'L','name'=>'Leave','color'=>'#656565','text_color'=>'#FFFFFF','has_note'=>true]];
}
$base = ['leave_year'=>2026,'start_date'=>'2026-10-26','end_date'=>'2026-10-27','date_summary'=>'26 Oct 2026 – 27 Oct 2026','periods'=>[['start_date'=>'2026-10-26','end_date'=>'2026-10-27']],
    'requested_days'=>2.0,'booked_bank_holidays'=>[],'reason'=>'A short note about this request.','balance_available_days'=>21.0,'balance_remaining_days'=>21.0,
    'supervisor_note'=>'','rota_linked'=>true,'rota_preview'=>['days'=>array_slice($days,0,2),'truncated_days'=>0]];
$requests = [];
foreach (['approved','pending','conditional','cancelled'] as $index=>$status) {
    $request = ['id'=>$index+1,'status'=>$status] + $base;
    if ($status === 'conditional') $request['supervisor_note'] = 'Please confirm these conditions before the request is approved.';
    $requests[] = $request;
}
$requests[] = ['id'=>5,'status'=>'approved','date_summary'=>'26 Oct 2026 – 8 Nov 2026','reason'=>str_repeat('LongReferenceWithoutSpaces',20),'rota_preview'=>['days'=>$days,'truncated_days'=>5]] + $base;
$leaveData = ['year'=>2026,'balance'=>['available_days'=>21.0,'allowance_days'=>28.0,'adjustment_days'=>0.0,'used_days'=>7.0,'pending_days'=>0.0,'remaining_days'=>21.0], 'requests'=>$requests];
?><!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Leave Mobile Layout</title></head><body><?php require dirname(__DIR__) . '/views/leave.php'; ?>
<section class="page-content"><h2>Shared Admin Preview</h2><div class="leave-review-grid"><article class="leave-review-card panel fixture-admin-review"><header><span class="person-avatar">SC</span><span><strong>A Colleague With a Long Display Name</strong></span><span class="leave-status conditional">Conditional Approval</span></header><?php $request=$base; $leaveRotaPreviewVariant='admin'; require dirname(__DIR__) . '/views/_leave-rota-preview.php'; ?><div class="leave-request-meta"><small class="rota-link-state linked">Linked to Rota</small><span class="leave-request-balance"><b>21</b> available · 21 remaining</span></div></article></div></section></body></html>
