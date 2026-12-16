"""A packaged strategy may require a read-only list absent from global config."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_lab import HERE, PUBLIC, PHP


class DeviceFactoryList(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root=Path(tmp.name)
        root=self.root
        web=root/'webui/web/public'
        web.mkdir(parents=True)
        for f in [*PUBLIC.glob('*.php'),*HERE.glob('device-profiles-*.php')]:
            shutil.copyfile(f,web/f.name)
        (root/'support').symlink_to(HERE.parents[1]/'support',target_is_directory=True)
        platform=web/'platform.php'
        platform.write_text(platform.read_text().replace("'/opt/share/nfqws2-asus'","'"+str(root/"share")+"'"))
        pack=web/'zapret2-pack'
        shutil.copytree(PUBLIC/'zapret2-pack',pack)
        pool=json.loads((pack/'resources.json').read_text())
        key,resource=next((k,x)for k,x in pool.items()if x['name'].startswith('z2-pack-'))
        self.name=resource['name']
        self.factory=root/'share/factory/lists'/self.name
        self.factory.parent.mkdir(parents=True)
        shutil.copyfile(HERE.parents[1]/'asus/zapret2-pack-lists'/self.name,self.factory)
        self.assertEqual(hashlib.sha256(self.factory.read_bytes()).hexdigest(),resource['sha256'])
        self.pins={'lists/'+self.name:dict(bytes=resource['byte_length'],sha256=resource['sha256'])}
        self.entry=next(x['id'] for x in json.loads((pack/'catalog.json').read_text())['entries']
                        if x['group']=='presets' and not x.get('unavailable') and not x.get('resident'))
        # One real factory file, no unrelated Lua or external dependencies.
        (pack/'presets.json').write_text(json.dumps({self.entry:{
            'config':'NFQWS_ARGS="--filter-tcp=443 --hostlist=RESOURCE_1"\n',
            'resources':[key]}}))
        (root/'private').mkdir(mode=0o700)
        for path in ('engines','config/blobs','config/lists','config/lua'):
            (root/path).mkdir(parents=True)
        # Match the installed resource directory even under a private build umask.
        (root/'engines').chmod(0o755)
        self.config=root/'config/nfqws2.conf'
        self.config.write_text('NFQWS_ARGS="--filter-tcp=80"\nTCP_PORTS=80,443\nIPV6_ENABLED=0\n')
        self.original=self.config.read_bytes()
        self.active=root/'config/lists'/self.name

    def assign(self,check_only=False):
        script="""$r=$argv[1];$p=$r.'/webui/web/public/';
        require $p.'platform.php';require $p.'import-config.php';require $p.'share-resources.php';
        require $p.'import-plan.php';require $argv[2].'/openwrt/config.php';require $p.'device-profiles-library.php';
        $s=new NfqwsDeviceProfilesLibrary($r.'/private',$r.'/engines',$r.'/config',(int)$argv[3],json_decode($argv[4],true));
        try{$a=$s->preset('pack:'.$argv[5],$argv[6]==='1');$out=['id'=>$a['id'],'n'=>count($s->listing())];}
        catch(Throwable $e){$out=['error'=>$e->getMessage()];}
        echo json_encode($out,JSON_THROW_ON_ERROR);"""
        res=subprocess.run([PHP,'-n','-r',script,str(self.root),str(HERE.parents[1]),
                            str(os.getuid()),json.dumps(self.pins),self.entry,str(int(check_only))],
                           capture_output=True,text=True,timeout=12)
        self.assertEqual(res.returncode,0,res.stdout+res.stderr)
        self.assertFalse(res.stderr,res.stderr)
        self.assertEqual(self.config.read_bytes(),self.original)
        return json.loads(res.stdout)

    def test_capacity_check_resolves_the_same_id_without_saving(self):
        peek=self.assign(True)
        self.assertEqual(peek['n'],0)
        self.assertFalse(self.active.exists())
        saved=self.assign()
        self.assertEqual(saved,dict(id=peek['id'],n=1))
        self.assertEqual(self.assign(True),saved)

    def test_isolated_copy_and_reuse(self):
        info=self.assign()
        self.assertNotIn('error',info)
        self.assertEqual(info['n'],1)
        self.assertFalse(self.active.exists())
        isolated=self.root/'engines'/info['id']/'lists'/self.name
        self.assertEqual(isolated.read_bytes(),self.factory.read_bytes())
        self.assertNotEqual(isolated.stat().st_ino,self.factory.stat().st_ino)
        self.assertEqual(self.assign(),info)
        self.assertFalse(self.active.exists())

    def test_missing_resource_root_created_with_service_permissions(self):
        engines=self.root/'engines'
        engines.rmdir()
        self.assertNotIn('error',self.assign(check_only=True))
        self.assertFalse(engines.exists())
        self.assertNotIn('error',self.assign())
        self.assertEqual(engines.stat().st_mode & 0o777,0o755)
        self.assertEqual((self.root/'private').stat().st_mode & 0o777,0o700)

    def test_existing_private_root_is_never_relaxed(self):
        engines=self.root/'engines'
        engines.chmod(0o700)
        self.assertEqual(self.assign(),{'error':'storage_unavailable'})
        self.assertEqual(engines.stat().st_mode & 0o777,0o700)
        self.assertFalse(any(engines.iterdir()))
        self.assertEqual(self.config.read_bytes(),self.original)

    def test_unverified_bytes_rejected(self):
        self.factory.write_bytes(b'changed')
        self.assertEqual(self.assign(),{'error':'profile_import_incomplete'})
        self.assertFalse(self.active.exists())
        self.assertFalse(any((self.root/'engines').iterdir()))

    def test_personal_list_is_not_overwritten(self):
        self.active.write_bytes(b'personal')
        self.assertEqual(self.assign(),{'error':'profile_import_incomplete'})
        self.assertEqual(self.active.read_bytes(),b'personal')
        self.assertFalse(any((self.root/'engines').iterdir()))
