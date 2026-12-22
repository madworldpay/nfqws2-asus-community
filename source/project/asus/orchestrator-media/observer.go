package main

import (
	"encoding/hex"
	"fmt"
	"io"
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
)

const (
	protocolHeader = "NFQWS2-MEDIA-1"
	maxRequests    = 64
	maxRequestSize = 16384
	maxReplyBytes  = 16777216
	maxReplyPkts   = 1048576
	samplePeriod   = 5 * time.Second
)

var runtimePattern = regexp.MustCompile(`^/(?:var/|tmp/)?run/nfqws2-orchestrator-media\.[A-Za-z0-9]{6}$`)

type engineIdentity struct {
	uid, gid uint32
}

type request struct {
	token uint32
	flow  tuple
}

type delivery struct {
	flow                                tuple
	last                                counters
	replyBytes, replyPackets, intervals uint64
}

func decodeAddr(value string) (netip.Addr, bool) {
	if len(value) != 8 && len(value) != 32 {
		return netip.Addr{}, false
	}
	b, err := hex.DecodeString(value)
	if err != nil {
		return netip.Addr{}, false
	}
	address, ok := netip.AddrFromSlice(b)
	return address, ok && !address.IsUnspecified() && !address.IsMulticast() && !address.Is4In6()
}

func parseRequests(raw, session string) ([]request, bool) {
	if len(raw) > maxRequestSize || !strings.HasSuffix(raw, "\n") {
		return nil, false
	}
	lines := strings.Split(strings.TrimSuffix(raw, "\n"), "\n")
	if len(lines) > maxRequests+1 || lines[0] != protocolHeader+"\t"+session {
		return nil, false
	}
	requests := make([]request, 0, len(lines)-1)
	tokens := make(map[uint32]bool)
	flows := make(map[tuple]bool)
	for _, line := range lines[1:] {
		f := strings.Split(line, "\t")
		if len(f) != 7 || f[0] != "W" {
			return nil, false
		}
		token, err := strconv.ParseUint(f[1], 10, 31)
		port, portErr := strconv.ParseUint(f[4], 10, 16)
		dstPort, dstErr := strconv.ParseUint(f[6], 10, 16)
		source, sourceOK := decodeAddr(f[3])
		dest, destOK := decodeAddr(f[5])
		var proto uint8
		switch f[2] {
		case "tcp":
			proto = syscall.IPPROTO_TCP
		case "udp":
			proto = syscall.IPPROTO_UDP
		default:
			return nil, false
		}
		if err != nil || token == 0 || portErr != nil || port == 0 || dstErr != nil || dstPort != 443 ||
			!sourceOK || !destOK || source.Is4() != dest.Is4() {
			return nil, false
		}
		t := tuple{src: source, dst: dest, source: uint16(port), dest: uint16(dstPort), protocol: proto}
		if tokens[uint32(token)] || flows[t] {
			return nil, false
		}
		tokens[uint32(token)], flows[t] = true, true
		requests = append(requests, request{token: uint32(token), flow: t})
	}
	return requests, true
}

func cappedAdd(total, delta, maximum uint64) uint64 {
	if total >= maximum || delta >= maximum-total {
		return maximum
	}
	return total + delta
}

func advance(previous *delivery, r request, sample counters) delivery {
	next := delivery{flow: r.flow, last: sample}
	if previous == nil || previous.flow != r.flow ||
		previous.last.id != sample.id || previous.last.start != sample.start ||
		sample.originalPackets < previous.last.originalPackets || sample.originalBytes < previous.last.originalBytes ||
		sample.replyPackets < previous.last.replyPackets || sample.replyBytes < previous.last.replyBytes {
		return next
	}
	bytes := sample.replyBytes - previous.last.replyBytes
	packets := sample.replyPackets - previous.last.replyPackets
	next.replyBytes, next.replyPackets, next.intervals = previous.replyBytes, previous.replyPackets, previous.intervals
	// Count only substantial intervals with traffic in both directions. The
	// Lua consumer requires two such intervals from this same connection.
	if bytes >= 16384 && packets >= 8 &&
		sample.originalPackets-previous.last.originalPackets >= 2 &&
		sample.originalBytes-previous.last.originalBytes >= 64 {
		next.replyBytes = cappedAdd(next.replyBytes, bytes, maxReplyBytes)
		next.replyPackets = cappedAdd(next.replyPackets, packets, maxReplyPkts)
		next.intervals = cappedAdd(next.intervals, 1, 64)
	}
	return next
}

func sameFile(a, b syscall.Stat_t) bool {
	return a.Dev == b.Dev && a.Ino == b.Ino && a.Mode == b.Mode && a.Uid == b.Uid &&
		a.Gid == b.Gid && a.Nlink == b.Nlink && a.Size == b.Size && a.Mtim == b.Mtim && a.Ctim == b.Ctim
}

func readRequests(dirFD int, session string, user engineIdentity) []request {
	fd, err := syscall.Openat(dirFD, "flows.tsv", syscall.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil
	}
	f := os.NewFile(uintptr(fd), "flows.tsv")
	defer f.Close()
	var before, after syscall.Stat_t
	if syscall.Fstat(fd, &before) != nil || before.Mode&syscall.S_IFMT != syscall.S_IFREG ||
		before.Nlink != 1 || before.Uid != user.uid || before.Gid != user.gid ||
		before.Mode&0777 != 0600 && before.Mode&0777 != 0640 && before.Mode&0777 != 0644 ||
		before.Size <= 0 || before.Size > maxRequestSize {
		return nil
	}
	data, err := io.ReadAll(io.LimitReader(f, maxRequestSize+1))
	if err != nil || len(data) != int(before.Size) ||
		syscall.Fstat(fd, &after) != nil || !sameFile(before, after) {
		return nil
	}
	values, valid := parseRequests(string(data), session)
	if !valid {
		return nil
	}
	return values
}

func sampleRequests(requests []request, old map[uint32]delivery) map[uint32]delivery {
	next := make(map[uint32]delivery)
	if len(requests) == 0 {
		return next
	}
	socket, err := openConntrack()
	if err != nil {
		return next
	}
	defer socket.close()
	deadline := time.Now().Add(750 * time.Millisecond)
	for _, item := range requests {
		if time.Now().After(deadline) {
			break
		}
		sample, found, err := socket.get(item.flow)
		if err != nil {
			// A missing capability or unavailable netlink path is unknown.
			// Do not retain earlier samples across a failed polling interval.
			return map[uint32]delivery{}
		}
		if !found {
			continue
		}
		var previous *delivery
		if value, ok := old[item.token]; ok {
			previous = &value
		}
		next[item.token] = advance(previous, item, sample)
	}
	return next
}

func writeSnapshot(dir, session string, observations map[uint32]delivery, user engineIdentity) error {
	f, err := os.CreateTemp(dir, ".snapshot-")
	if err != nil {
		return err
	}
	path := f.Name()
	defer os.Remove(path)
	if _, err = fmt.Fprintf(f, "%s\t%s\t%d\n", protocolHeader, session, time.Now().Unix()); err == nil {
		keys := make([]int, 0, len(observations))
		for id := range observations {
			keys = append(keys, int(id))
		}
		sort.Ints(keys)
		for _, rawID := range keys {
			value := observations[uint32(rawID)]
			if _, err = fmt.Fprintf(f, "R\t%d\t%d\t%d\t%d\n", rawID, value.replyBytes, value.replyPackets, value.intervals); err != nil {
				break
			}
		}
	}
	if err == nil {
		err = f.Chown(0, int(user.gid))
	}
	if err == nil {
		err = f.Chmod(0640)
	}
	closeErr := f.Close()
	if err != nil {
		return err
	}
	if closeErr != nil {
		return closeErr
	}
	return os.Rename(path, filepath.Join(dir, "snapshot.tsv"))
}

func startTicks(pid int) (string, bool) {
	raw, err := os.ReadFile(fmt.Sprintf("/proc/%d/stat", pid))
	if err != nil {
		return "", false
	}
	end := strings.LastIndexByte(string(raw), ')')
	if end < 0 {
		return "", false
	}
	fields := strings.Fields(string(raw[end+1:]))
	if len(fields) <= 19 || fields[0] == "Z" {
		return "", false
	}
	_, err = strconv.ParseUint(fields[19], 10, 64)
	return fields[19], err == nil
}

func safeParent(path string) bool {
	real, err := filepath.EvalSymlinks(path)
	if err != nil {
		return false
	}
	switch real {
	case "/var/run", "/run":
	case "/tmp/run":
		var info syscall.Stat_t
		if syscall.Lstat("/tmp", &info) != nil || info.Uid != 0 ||
			info.Mode&syscall.S_IFMT != syscall.S_IFDIR || info.Mode&0022 != 0 && info.Mode&syscall.S_ISVTX == 0 {
			return false
		}
	default:
		return false
	}
	var info syscall.Stat_t
	return syscall.Lstat(real, &info) == nil && info.Uid == 0 &&
		info.Mode&syscall.S_IFMT == syscall.S_IFDIR && info.Mode&0022 == 0
}

func openDirectory(dir string) (int, engineIdentity, error) {
	var user engineIdentity
	if !runtimePattern.MatchString(dir) || !safeParent(filepath.Dir(dir)) {
		return -1, user, fmt.Errorf("unsafe observer parent")
	}
	root, err := syscall.Open(dir, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return -1, user, err
	}
	defer syscall.Close(root)
	var info syscall.Stat_t
	if syscall.Fstat(root, &info) != nil || info.Uid != 0 || info.Gid == 0 || info.Mode&07777 != 0710 {
		return -1, user, fmt.Errorf("unsafe observer directory")
	}
	user.gid = info.Gid
	fd, err := syscall.Openat(root, "requests", syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return -1, user, err
	}
	if syscall.Fstat(fd, &info) != nil || info.Uid == 0 || info.Gid != user.gid || info.Mode&07777 != 0700 {
		syscall.Close(fd)
		return -1, user, fmt.Errorf("unsafe request directory")
	}
	user.uid = info.Uid
	return fd, user, nil
}

func processIdentity(pid int) (engineIdentity, bool) {
	raw, err := os.ReadFile(fmt.Sprintf("/proc/%d/status", pid))
	if err != nil {
		return engineIdentity{}, false
	}
	var user engineIdentity
	for _, line := range strings.Split(string(raw), "\n") {
		fields := strings.Fields(line)
		if len(fields) != 5 || (fields[0] != "Uid:" && fields[0] != "Gid:") {
			continue
		}
		id, err := strconv.ParseUint(fields[2], 10, 32)
		if err != nil || id == 0 {
			return engineIdentity{}, false
		}
		if fields[0] == "Uid:" {
			user.uid = uint32(id)
		} else {
			user.gid = uint32(id)
		}
	}
	return user, user.uid != 0 && user.gid != 0
}

func conntrackAvailable() bool {
	if os.Geteuid() != 0 {
		return false
	}
	socket, err := openConntrack()
	if err != nil {
		return false
	}
	defer socket.close()
	// A nonexistent original tuple is enough to confirm the read-only
	// request is supported. No connection is opened or changed here.
	loop := netip.MustParseAddr("127.0.0.1")
	_, _, err = socket.get(tuple{src: loop, dst: loop, source: 1, dest: 443, protocol: syscall.IPPROTO_UDP})
	return err == nil
}

func cleanup(dir string) {
	// Stop the dropped-UID engine from replacing request files during cleanup.
	_ = os.Chmod(filepath.Join(dir, "requests"), 0)
	for _, name := range []string{"requests/flows.tsv", "requests/flows.tmp", "requests", "snapshot.tsv", "stop", "worker.pid"} {
		os.Remove(filepath.Join(dir, name))
	}
	os.Remove(dir)
}

func run(dir string, pid int, expectedTicks string) error {
	if os.Geteuid() != 0 || pid <= 1 {
		return fmt.Errorf("observer requires the service administrator")
	}
	fd, user, err := openDirectory(dir)
	if err != nil {
		return err
	}
	defer syscall.Close(fd)
	// Only the expected dropped-UID process can own this observation.
	identity, ok := processIdentity(pid)
	if !ok || identity != user {
		cleanup(dir)
		return fmt.Errorf("observer process identity mismatch")
	}
	session := filepath.Base(dir)
	previous := make(map[uint32]delivery)
	for {
		ticks, alive := startTicks(pid)
		if !alive || ticks != expectedTicks {
			cleanup(dir)
			return nil
		}
		if _, err = os.Lstat(filepath.Join(dir, "stop")); err == nil {
			cleanup(dir)
			return nil
		}
		requests := readRequests(fd, session, user)
		previous = sampleRequests(requests, previous)
		if err = writeSnapshot(dir, session, previous, user); err != nil {
			// Preserve a valid directory while this core is alive. The
			// normal reconciliation can restart the optional sampler.
			os.Remove(filepath.Join(dir, "snapshot.tsv"))
			os.Remove(filepath.Join(dir, "worker.pid"))
			return err
		}
		time.Sleep(samplePeriod)
	}
}

func main() {
	if len(os.Args) == 2 && os.Args[1] == "--available" {
		if !conntrackAvailable() {
			os.Exit(1)
		}
		return
	}
	if len(os.Args) != 4 {
		os.Exit(2)
	}
	pid, err := strconv.Atoi(os.Args[2])
	if err != nil || run(os.Args[1], pid, os.Args[3]) != nil {
		os.Exit(1)
	}
}
