<?php
declare(strict_types=1);
function hub_employee_shift_api(string $path,string $method,array $actor):never
{
    try{
        if(!ERCHub\EmployeeShiftRepository::canManage($actor))hub_json(['ok'=>false,'error'=>'You cannot manage employee shifts.'],403);
        if($path==='/api/admin/employee-shifts'&&$method==='GET')hub_json(['ok'=>true,'data'=>hub_employee_shifts()->overview($actor)]);
        if ($path === '/api/admin/employee-shifts/working-hours' && $method === 'POST') {
            $defaults = hub_portal_settings()->saveRotaWorkingHoursDefaults(hub_json_input(), $actor);
            hub_json(['ok' => true, 'data' => $defaults]);
        }
        if ($path === '/api/admin/employee-shifts/shift-blocks' && $method === 'POST') {
            $lengths = hub_portal_settings()->saveRotaShiftBlockLengths(hub_json_input(), $actor);
            hub_json(['ok' => true, 'data' => $lengths]);
        }
        if (preg_match('#^/api/admin/employee-shifts/(\d+)$#D', $path, $match) && $method === 'POST') {
            $input = hub_json_input();
            $shift = hub_employee_shifts()->save((int) $match[1], $input, $actor);
            if ($shift['revision'] !== (int) $input['revision']) {
                hub_rota()->settingsChanged($actor, 'Employee shift type updated');
            }
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'data' => hub_employee_shifts()->overview($actor)]);
        }
        if(preg_match('#^/api/admin/employee-shifts/(\d+)/(history|pending)$#D',$path,$match)&&$method==='GET')hub_json(['ok'=>true,'data'=>$match[2]==='history'?hub_employee_shifts()->history((int)$match[1],$actor):hub_leave()->pendingShiftReview((int)$match[1],$actor)]);
        if(preg_match('#^/api/admin/employee-shifts/leave/(\d+)/recalculate$#D',$path,$match)&&$method==='POST'){$data=hub_leave()->recalculatePendingShift((int)$match[1],hub_json_input(),$actor);hub_live_updates()->touch('leave');hub_json(['ok'=>true,'data'=>$data]);}
        hub_json(['ok'=>false,'error'=>'Shift assignment route not found.'],404);
    }catch(RuntimeException $error){$code=in_array($error->getCode(),[403,409],true)?$error->getCode():500;if($code===500)throw$error;hub_json(['ok'=>false,'error'=>$error->getMessage()],$code);}
}
