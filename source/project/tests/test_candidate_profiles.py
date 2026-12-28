"""Exercise the production update admission decision with actual private files."""
from test_dpi_normalize import ROOT, PHP
import os
import subprocess
import tempfile
import unittest


class ProfileUpdateTests(unittest.TestCase):
    def test_only_live_jobs_prevent_updates(self):
        php = r"""
        require $argv[4]."/platform.php";
        class AsusShareResources {}
        class AsusImportPlan {}
        class NfqwsNativeConfig {}
        require $argv[1].'/device-profiles-runtime.php';
        $state = new NfqwsDeviceProfilesState($argv[2], (int)$argv[3]);
        $class = new ReflectionClass(NfqwsDeviceProfilesRuntime::class);
        $runtime = $class->newInstanceWithoutConstructor();
        $class->getProperty('store')->setValue($runtime, $state);
        $state->write('active.json',['draft'=>['mode'=>'split']]);
        $state->write('pending.json',['id'=>'old']);
        foreach (['queued'=>true,'running'=>true,'succeeded'=>false,'failed'=>false] as $status=>$expected) {
            $state->write('job.json',['state'=>$status]);
            if ($runtime->blocksUpdate() !== $expected) throw new Exception($status);
        }
        $state->write('job.json',['state'=>'failed','code'=>'recovery_required']);
        if (!$runtime->blocksUpdate()) throw new Exception('recovery');
        $state->write('job.json',null);
        if ($runtime->blocksUpdate()) throw new Exception('split');
        """
        from pathlib import Path
        import shutil
        for variant in ['asus', 'experimental']:
            with self.subTest(variant=variant), tempfile.TemporaryDirectory() as root:
                payload = Path(root) / 'payload'
                shutil.copytree(ROOT / 'experimental/device-profiles', payload)
                shutil.copyfile(ROOT / variant / 'device-profiles/device-profiles-runtime.php',payload / 'device-profiles-runtime.php')
                result = subprocess.run([PHP, '-n', '-r', php, payload,
                                         str(Path(root) / 'state'), str(os.getuid()), ROOT / "webui/web/public"], capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
