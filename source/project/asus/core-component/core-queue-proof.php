<?php
declare(strict_types=1);

/** Read-only evidence for a queue and daemon in the current network namespace. */
final class AsusCoreQueueProof
{
    private const TABLE_LIMIT = 65536;
    private const ROW_LIMIT = 4096;
    private const FD_LIMIT = 1024;
    private const UINT32 = '4294967295';
    private const UINT64 = '18446744073709551615';

    public function __construct(private string $proc = '/proc') {}

    /** A preflight observation only. The kernel bind still decides availability. */
    public function queueFree(int $queue): bool
    {
        if ($queue < 0 || $queue > 65535) return false;
        try {
            if ($this->queuePeer($queue) !== null) return false;
            $this->socketInode(null);
            return $this->queuePeer($queue) === null;
        } catch (RuntimeException | ValueError) {
            return false;
        }
    }

    public function owns(int $queue, int $pid, string $expectedExecutable): bool
    {
        if ($queue < 0 || $queue > 65535 || $pid < 2) return false;
        try {
            $process = $this->processIdentity($pid, $expectedExecutable);
            $socket = $this->queueSocket($queue);
            $target = 'socket:['.$socket[1].']';
            $fd = $this->socketDescriptor($pid, $target);

            // Counters can change on each read. Prove the same peer, inode and process.
            return $this->queueSocket($queue) === $socket &&
                @readlink($fd) === $target &&
                $this->processIdentity($pid, $expectedExecutable) === $process;
        } catch (RuntimeException | ValueError) {
            return false;
        }
    }

    private static function decimal(string $value, string $max): bool
    {
        return preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1 &&
            (strlen($value) < strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) <= 0));
    }

    private static function word32(string $value): bool
    {
        // Old kernels print u32 port IDs and some counters through signed formats.
        return str_starts_with($value, '-')
            ? $value !== '-0' && self::decimal(substr($value, 1), '2147483648')
            : self::decimal($value, self::UINT32);
    }

    private function procFile(string $suffix, int $limit): string
    {
        $path = $this->proc.$suffix;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000) throw new RuntimeException('queue_unavailable');
        $raw = @file_get_contents($path, false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit || str_contains($raw, "\0") ||
            ($raw !== '' && !str_ends_with($raw, "\n"))) {
            throw new RuntimeException('queue_unavailable');
        }
        return $raw;
    }

    private function table(string $suffix): array
    {
        $lines = explode("\n", substr($this->procFile($suffix, self::TABLE_LIMIT), 0, -1));
        if (count($lines) > self::ROW_LIMIT) throw new RuntimeException('queue_unavailable');
        return $lines;
    }

    private static function columns(string $row): array
    {
        return preg_split('/[ \t]+/', trim($row, " \t"));
    }

    private function queuePeer(int $queue): ?string
    {
        $peer = null;
        $seen = [];
        foreach ($this->table('/net/netfilter/nfnetlink_queue') as $line) {
            if ($line === '') continue;
            $row = self::columns($line);
            if (count($row) !== 9 || !self::decimal($row[0], '65535') || isset($seen[$row[0]]) ||
                $row[1] === '0' || !self::word32($row[1]) || !self::word32($row[2]) ||
                !self::decimal($row[3], '2') || !self::decimal($row[4], self::UINT32) ||
                !self::word32($row[5]) || !self::word32($row[6]) || !self::word32($row[7]) || $row[8] !== '1') {
                throw new RuntimeException('queue_unavailable');
            }
            $seen[$row[0]] = true;
            if ($row[0] === (string)$queue) $peer = $row[1];
        }
        return $peer;
    }

    private function socketInode(?string $peer): ?string
    {
        $rows = $this->table('/net/netlink');
        $header = ['sk', 'Eth', 'Pid', 'Groups', 'Rmem', 'Wmem', 'Dump', 'Locks', 'Drops', 'Inode'];
        if (self::columns(array_shift($rows) ?? '') !== $header) throw new RuntimeException('queue_unavailable');
        $inode = null;
        $seen = [];
        $netfilterPeers = [];
        foreach ($rows as $line) {
            if ($line === '') continue;
            $row = self::columns($line);
            if (count($row) !== 10 || preg_match('/\A[0-9a-f]{1,16}\z/i', $row[0]) !== 1 ||
                !self::decimal($row[1], '255') || !self::word32($row[2]) ||
                preg_match('/\A[0-9a-f]{1,8}\z/i', $row[3]) !== 1 ||
                !self::word32($row[4]) || !self::word32($row[5]) ||
                preg_match('/\A(?:[0-9a-f]{1,16}|\(null\))\z/i', $row[6]) !== 1 ||
                !self::word32($row[7]) || !self::word32($row[8]) || !self::decimal($row[9], self::UINT64)) {
                throw new RuntimeException('queue_unavailable');
            }
            $seen[$row[9]] = ($seen[$row[9]] ?? 0) + 1;
            if ($row[1] !== '12' || $row[2] === '0') continue;
            if (isset($netfilterPeers[$row[2]])) throw new RuntimeException('queue_unavailable');
            $netfilterPeers[$row[2]] = true;
            if ($row[2] === $peer) $inode = $row[9];
        }
        if ($peer !== null && ($inode === null || $inode === '0' || $seen[$inode] !== 1)) {
            throw new RuntimeException('queue_unavailable');
        }
        return $inode;
    }

    private function queueSocket(int $queue): array
    {
        $peer = $this->queuePeer($queue);
        if ($peer === null) throw new RuntimeException('queue_unavailable');
        return [$peer, $this->socketInode($peer)];
    }

    private function socketDescriptor(int $pid, string $target): string
    {
        $directory = $this->proc.'/'.$pid.'/fd';
        $handle = @opendir($directory);
        if ($handle === false) throw new RuntimeException('queue_unavailable');
        $found = null;
        $count = 0;
        try {
            while (($fd = readdir($handle)) !== false) {
                if ($fd === '.' || $fd === '..') continue;
                if (++$count > self::FD_LIMIT || !self::decimal($fd, '2147483647')) {
                    throw new RuntimeException('queue_unavailable');
                }
                $path = $directory.'/'.$fd;
                $link = @readlink($path);
                if (!is_string($link) || strlen($link) > 4096) throw new RuntimeException('queue_unavailable');
                if ($link === $target) $found = $path;
            }
        } finally {
            closedir($handle);
        }
        if ($found === null) throw new RuntimeException('queue_unavailable');
        return $found;
    }

    private function processIdentity(int $pid, string $expectedExecutable): array
    {
        $stat = $this->procFile('/'.$pid.'/stat', 4096);
        $end = strrpos($stat, ') ');
        if ($end === false || !str_starts_with($stat, $pid.' (')) throw new RuntimeException('queue_unavailable');
        $fields = self::columns(rtrim(substr($stat, $end + 2), "\n"));
        $ticks = $fields[19] ?? '';
        if (preg_match('/\A[RSDTtKWPI]\z/', $fields[0]) !== 1 || !self::decimal($ticks, self::UINT64)) {
            throw new RuntimeException('queue_unavailable');
        }
        clearstatcache(true);
        $path = $this->proc.'/'.$pid.'/exe';
        $canonical = realpath($expectedExecutable);
        if ($canonical === false || @readlink($path) !== $canonical) throw new RuntimeException('queue_unavailable');
        $file = @stat($canonical);
        $process = @stat($path);
        if (!$file || !$process || ($file['mode'] & 0170000) !== 0100000 ||
            $file['dev'] !== $process['dev'] || $file['ino'] !== $process['ino']) {
            throw new RuntimeException('queue_unavailable');
        }
        return [$ticks, $canonical, $file['dev'], $file['ino']];
    }
}
