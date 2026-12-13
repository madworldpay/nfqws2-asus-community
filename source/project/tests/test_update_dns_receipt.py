import json
import os
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC


class UpdateDnsReceiptTests(unittest.TestCase):
    def run_resume(self, verified):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            opt = root / 'opt'
            status = opt / 'lib/opkg/status'
            status.parent.mkdir(parents=True)
            status.write_text('fixture status\n')
            control = opt / 'lib/nfqws2-asus/smartdns/control.sh'
            control.parent.mkdir(parents=True)
            launch = root / 'launch'
            control.write_text('#!/bin/sh\n[ "$1" = queue-resume ] || exit 2\n'
                               'printf "%s\\n" "${NFQWS2_SMARTDNS_UPDATE_DISPATCH-}" > '
                               + shlex.quote(str(launch)) + '\n')
            control.chmod(0o700)
            code = '''
            require $argv[1].'/update-worker.php';
            $owner=(int)$argv[3]; $root=$argv[2]; $opt=$root.'/opt';
            $store=new AsusUpdateStore($root.'/updates',$owner);
            $prepare=new AsusUpdatePrepare($store,environment:['opt'=>$opt,'owner'=>$owner]);
            $worker=new AsusUpdateWorker($store,$prepare,options:['owner'=>$owner]);
            $profile=AsusSmartDnsProfile::normalize(['schema_version'=>1,'upstreams'=>[
                ['id'=>'dns','label'=>'Fixture','protocol'=>'udp','address'=>'192.0.2.53','port'=>53,
                 'tls_name'=>'','url'=>'','bootstrap'=>[],'default'=>true,'domains'=>[]]],'records'=>[]]);
            $dns=new AsusSmartDnsStore($opt.'/etc/nfqws-asus-web/smartdns',$owner);
            $dns->saveIntent(['schema_version'=>1,'profile'=>$profile,'profile_hash'=>AsusSmartDnsProfile::hash($profile),
                'engine_sha'=>str_repeat('a',64),'source_request_id'=>str_repeat('b',32)]);
            $version='1.3.2-asus6+b118';
            $job=$store->reserve(str_repeat('c',64),str_repeat('d',32),
                ['package_version'=>$version,'revision'=>str_repeat('c',64)]);
            $store->update($job['id'],['state'=>'prepared']);
            $store->update($job['id'],['state'=>'applying']);
            $method=new ReflectionMethod($worker,'resumeDns');
            $method->invoke($worker,$job['id'],$version,$argv[4]==='yes');
            echo json_encode(['id'=>$job['id'],'status'=>AsusUpdateSmartDnsResume::report($store,$job['id']),
                'launch'=>trim(file_get_contents($root.'/launch')),'saved'=>$dns->intent()!==null],JSON_THROW_ON_ERROR);
            '''
            result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), str(root), str(os.getuid()),
                                     'yes' if verified else 'no'], capture_output=True, text=True, timeout=7)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            return json.loads(result.stdout)

    def test_unverified_settings_still_resume_with_consent_without_pending_receipt(self):
        result = self.run_resume(False)
        self.assertEqual(result['status'], 'unconfirmed')
        self.assertEqual(result['launch'], '')
        self.assertTrue(result['saved'])

    def test_verified_settings_resume_reports_with_operation_bound_receipt(self):
        result = self.run_resume(True)
        self.assertEqual(result['status'], 'pending')
        self.assertRegex(result['launch'], rf"^{result['id']}:[0-9a-f]{{32}}$")
        self.assertTrue(result['saved'])
