<?php
declare(strict_types=1);

function hub_personal_file_api(string $path,string $method,array $user): never
{
    try {
        $repo=hub_personal_files();
        if(!ERCHub\PersonalFileRepository::canView($user))hub_json(['ok'=>false,'error'=>'You do not have permission to view Personal Files.'],403);
        if($path==='/api/admin/p-files') {
            if($method==='GET')hub_json(['ok'=>true,'data'=>$repo->overview($user)]);
            if($method==='POST')hub_json(['ok'=>true,'file'=>$repo->saveFile(null,hub_json_input(),$user)],201);
        }
        if(preg_match('#^/api/admin/p-files/(\d+)(?:/(.*))?$#D',$path,$matches)) {
            $id=(int)$matches[1];$tail=$matches[2]??'';
            if($tail===''){
                if($method==='GET')hub_json(['ok'=>true,'file'=>$repo->detail($id,$user)]);
                if($method==='POST')hub_json(['ok'=>true,'file'=>$repo->saveFile($id,hub_json_input(),$user)]);
            }
            if($tail==='activity'&&$method==='GET')hub_json(['ok'=>true,'activity'=>$repo->history($id,$user,(int)($_GET['before']??0))]);
            if($tail==='linked'&&$method==='GET')hub_json(['ok'=>true,'groups'=>$repo->linked($id,$user)]);
            if(in_array($tail,['archive','restore','review'],true)&&$method==='POST')hub_json(['ok'=>true,'file'=>$repo->fileAction($id,$tail,hub_json_input(),$user)]);
            if(preg_match('#^checklists/(starter|review|leaver)$#D',$tail,$part)&&$method==='POST')hub_json(['ok'=>true,'file'=>$repo->checklist($id,$part[1],hub_json_input(),$user)]);
            if(preg_match('#^records(?:/(\d+))?$#D',$tail,$part)&&$method==='POST')hub_json(['ok'=>true,'file'=>$repo->saveRecord($id,isset($part[1])?(int)$part[1]:null,hub_json_input(),$user)]);
            if(preg_match('#^records/(\d+)/versions$#D',$tail,$part)&&$method==='GET')hub_json(['ok'=>true,'versions'=>$repo->versions($id,(int)$part[1],$user)]);
            if($tail==='documents'&&$method==='POST')hub_json(['ok'=>true,'file'=>$repo->upload($id,$_POST,$_FILES['documents']??null,$user)]);
            if(preg_match('#^documents/(\d+)/withdraw$#D',$tail,$part)&&$method==='POST')hub_json(['ok'=>true,'file'=>$repo->withdrawDocument($id,(int)$part[1],hub_json_input(),$user)]);
            if(preg_match('#^documents/(\d+)$#D',$tail,$part)&&$method==='GET') {
                $doc=$repo->download($id,(int)$part[1],$user);header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="document-'.(int)$doc['id'].'"; filename*=UTF-8\'\''.rawurlencode($doc['original_name']));header('Content-Length: '.filesize($doc['path']));readfile($doc['path']);exit;
            }
            if($tail==='export'&&$method==='GET') { $data=$repo->export($id,$user);header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="'.$data['reference'].'.json"');echo json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);exit; }
            if($tail==='bundle'&&$method==='GET') { $bundle=$repo->bundle($id,$user);try{header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="PF-'.sprintf('%06d',$id).'.zip"');header('Content-Length: '.filesize($bundle));readfile($bundle);}finally{@unlink($bundle);}exit; }
        }
        hub_json(['ok'=>false,'error'=>'Personal File route not found.'],404);
    } catch(RuntimeException $error) {
        $status=in_array($error->getCode(),[403,404,409],true)?$error->getCode():500;
        if($status===500)error_log($error->__toString());hub_json(['ok'=>false,'error'=>$status===500?'The Personal File could not be completed. Please try again.':$error->getMessage()],$status);
    }
}
