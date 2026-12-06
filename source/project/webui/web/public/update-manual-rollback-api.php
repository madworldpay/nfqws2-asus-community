<?php
require_once __DIR__.'/update-manual-rollback.php';

final class AsusManualRollbackApi
{
    public static function validate(array $post):void
    {
        $mode=$post['cmd']??null;
        if(!in_array($mode,['packagerollbackstatus','packagerollbackapply'],true))throw new RuntimeException('invalid_request');
        $expected=$mode==='packagerollbackapply'?['cmd','consent','csrf_token','request_id','revision']:['cmd','csrf_token'];
        $keys=array_keys($post);sort($keys,SORT_STRING);
        if($keys!==$expected||!is_string($post['csrf_token'])||strlen($post['csrf_token'])>128)
            throw new RuntimeException('invalid_request');
        if($mode==='packagerollbackapply'){
            if(!is_string($post['request_id'])||preg_match('/^[a-f0-9]{32}$/D',$post['request_id'])!==1||
                !is_string($post['revision'])||preg_match('/^[a-f0-9]{64}$/D',$post['revision'])!==1)
                throw new RuntimeException('invalid_request');
            if($post['consent']!=='rollback')throw new RuntimeException('consent_required');
        }
    }

    public static function dispatch(array $post):array
    {
        self::validate($post);
        if(NfqwsPlatform::current()!=='asus-entware'){
            if($post['cmd']==='packagerollbackstatus')return ['candidate'=>null,'operation'=>null];
            throw new RuntimeException('rollback_unavailable');
        }
        $panel=AsusManualRollbackPanel::installed();
        return $post['cmd']==='packagerollbackstatus'?$panel->status():$panel->start($post['revision'],$post['request_id']);
    }
}
