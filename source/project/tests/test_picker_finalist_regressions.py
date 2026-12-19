"""Repeated selection, progress, and portability of the winning learned list."""
from pathlib import Path
import subprocess
import tempfile
import unittest
from test_dpi_normalize import PHP, PUBLIC


FIXTURES = Path(__file__).resolve().with_name('fixtures')


class FinalistRegressionTests(unittest.TestCase):
    def run_fixture(self, name, *arguments):
        run = subprocess.run([PHP, '-n', str(FIXTURES / name), str(PUBLIC),
                              *map(str, arguments)], capture_output=True, text=True, timeout=30)
        self.assertEqual(run.returncode, 0, run.stderr + run.stdout)
        self.assertEqual(run.stderr, '')
        return run.stdout

    def test_ordinary_series_ranking_winning_seed_and_progress(self):
        output = self.run_fixture('picker-series-progress.php')
        self.assertIn('service tiebreak:', output)
        self.assertIn('AUTO fix: full earlier/later finalist selection', output)
        self.assertIn('progress: two 24-attempt rounds', output)

    def test_saved_winner_exports_and_retains_its_sealed_auto(self):
        with tempfile.TemporaryDirectory() as directory:
            resources = Path(directory) / 'resources'
            resources.mkdir(mode=0o700)
            output = self.run_fixture('picker-sealed-auto-export.php', resources)
        self.assertIn('AUTO fix: old sealed recovery, legacy fallback', output)


if __name__ == '__main__':
    unittest.main()
