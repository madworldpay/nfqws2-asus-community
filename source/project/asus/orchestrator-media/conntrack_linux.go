package main

import (
	"bytes"
	"encoding/binary"
	"errors"
	"fmt"
	"net/netip"
	"syscall"
	"time"
)

// Linux UAPI, linux/netfilter/nfnetlink.h and nfnetlink_conntrack.h.
// Only CT_GET with a complete original tuple is used. It neither dumps
// unrelated entries nor clears any counters.
const (
	ctGet          = 1<<8 | 1
	ctNew          = 1 << 8
	nested         = 1 << 15
	attrTypeMask   = 0x3fff
	ctTupleOrig    = 1
	ctStatus       = 3
	ctCountersOrig = 9
	ctCountersRepl = 10
	ctID           = 12
	ctZone         = 18
	ctTimestamp    = 20

	tupleIP    = 1
	tupleProto = 2
	ip4Source  = 1
	ip4Dest    = 2
	ip6Source  = 3
	ip6Dest    = 4
	protoNum   = 1
	protoSrc   = 2
	protoDst   = 3

	counterPackets = 1
	counterBytes   = 2
	counterPad     = 5
	timestampStart = 1
	timestampPad   = 3

	statusConfirmed = 1 << 3
	statusDying     = 1 << 9
)

type tuple struct {
	src, dst     netip.Addr
	source, dest uint16
	protocol     uint8
}

type counters struct {
	id                             uint32
	start                          uint64
	originalPackets, originalBytes uint64
	replyPackets, replyBytes       uint64
}

func align4(length int) int { return (length + 3) &^ 3 }

func attr(kind uint16, value []byte) []byte {
	length := 4 + len(value)
	out := make([]byte, align4(length))
	binary.NativeEndian.PutUint16(out[0:2], uint16(length))
	binary.NativeEndian.PutUint16(out[2:4], kind)
	copy(out[4:], value)
	return out
}

func be16(value uint16) []byte {
	out := make([]byte, 2)
	binary.BigEndian.PutUint16(out, value)
	return out
}

func tupleAttribute(t tuple) (byte, []byte) {
	family := byte(syscall.AF_INET6)
	var ip []byte
	if t.src.Is4() {
		family = syscall.AF_INET
		ip = append(attr(ip4Source, t.src.AsSlice()), attr(ip4Dest, t.dst.AsSlice())...)
	} else {
		ip = append(attr(ip6Source, t.src.AsSlice()), attr(ip6Dest, t.dst.AsSlice())...)
	}
	proto := attr(protoNum, []byte{t.protocol})
	proto = append(proto, attr(protoSrc, be16(t.source))...)
	proto = append(proto, attr(protoDst, be16(t.dest))...)
	value := append(attr(tupleIP|nested, ip), attr(tupleProto|nested, proto)...)
	return family, attr(ctTupleOrig|nested, value)
}

func requestFor(t tuple, seq uint32) []byte {
	family, payload := tupleAttribute(t)
	msg := make([]byte, syscall.NLMSG_HDRLEN+4)
	binary.NativeEndian.PutUint32(msg[0:4], uint32(len(msg)+len(payload)))
	binary.NativeEndian.PutUint16(msg[4:6], ctGet)
	binary.NativeEndian.PutUint16(msg[6:8], syscall.NLM_F_REQUEST)
	binary.NativeEndian.PutUint32(msg[8:12], seq)
	msg[syscall.NLMSG_HDRLEN] = family
	return append(msg, payload...)
}

func attributes(raw []byte) (map[uint16][]byte, bool) {
	return attributesPadded(raw, 0)
}

func attributesPadded(raw []byte, padding uint16) (map[uint16][]byte, bool) {
	values := make(map[uint16][]byte)
	for len(raw) != 0 {
		if len(raw) < 4 {
			return nil, false
		}
		length := int(binary.NativeEndian.Uint16(raw[:2]))
		kind := binary.NativeEndian.Uint16(raw[2:4]) & attrTypeMask
		if length < 4 || align4(length) > len(raw) {
			return nil, false
		}
		// CTA_COUNTERS_PAD and CTA_TIMESTAMP_PAD may repeat when the
		// kernel aligns its 64-bit attributes on 32-bit platforms.
		if padding != 0 && kind == padding {
			if length != 4 {
				return nil, false
			}
			raw = raw[align4(length):]
			continue
		}
		if _, exists := values[kind]; exists {
			return nil, false
		}
		values[kind] = raw[4:length]
		raw = raw[align4(length):]
	}
	return values, true
}

func matchesTuple(raw []byte, expected tuple) bool {
	fields, ok := attributes(raw)
	if !ok {
		return false
	}
	ip, ok := attributes(fields[tupleIP])
	if !ok {
		return false
	}
	proto, ok := attributes(fields[tupleProto])
	if !ok || len(proto[protoNum]) != 1 || len(proto[protoSrc]) != 2 || len(proto[protoDst]) != 2 {
		return false
	}
	sourceIP, destIP := ip[ip6Source], ip[ip6Dest]
	if expected.src.Is4() {
		sourceIP, destIP = ip[ip4Source], ip[ip4Dest]
	}
	return bytes.Equal(sourceIP, expected.src.AsSlice()) &&
		bytes.Equal(destIP, expected.dst.AsSlice()) &&
		proto[protoNum][0] == expected.protocol &&
		binary.BigEndian.Uint16(proto[protoSrc]) == expected.source &&
		binary.BigEndian.Uint16(proto[protoDst]) == expected.dest
}

func parseCounters(raw []byte) (packets, octets uint64, ok bool) {
	fields, valid := attributesPadded(raw, counterPad)
	if !valid || len(fields[counterPackets]) != 8 || len(fields[counterBytes]) != 8 {
		return 0, 0, false
	}
	return binary.BigEndian.Uint64(fields[counterPackets]), binary.BigEndian.Uint64(fields[counterBytes]), true
}

func responseCounters(raw []byte, expected tuple) (counters, bool) {
	var result counters
	if len(raw) < 4 || raw[1] != 0 {
		return result, false
	}
	family := byte(syscall.AF_INET6)
	if expected.src.Is4() {
		family = syscall.AF_INET
	}
	if raw[0] != family {
		return result, false
	}
	fields, ok := attributes(raw[4:])
	if !ok || !matchesTuple(fields[ctTupleOrig], expected) ||
		len(fields[ctID]) != 4 || len(fields[ctStatus]) != 4 {
		return result, false
	}
	// The engine's outbound packet is captured before source NAT. The lookup
	// uses that original tuple in the default zone. A reply tuple collision or
	// an explicit non-default zone must never be treated as our connection.
	if zone, present := fields[ctZone]; present && (len(zone) != 2 || binary.BigEndian.Uint16(zone) != 0) {
		return result, false
	}
	status := binary.BigEndian.Uint32(fields[ctStatus])
	if status&statusConfirmed == 0 || status&statusDying != 0 {
		return result, false
	}
	result.id = binary.BigEndian.Uint32(fields[ctID])
	if rawTimestamp, present := fields[ctTimestamp]; present {
		times, valid := attributesPadded(rawTimestamp, timestampPad)
		if !valid || len(times[timestampStart]) != 8 {
			return result, false
		}
		result.start = binary.BigEndian.Uint64(times[timestampStart])
	}
	result.originalPackets, result.originalBytes, ok = parseCounters(fields[ctCountersOrig])
	if !ok {
		return result, false
	}
	result.replyPackets, result.replyBytes, ok = parseCounters(fields[ctCountersRepl])
	return result, ok
}

type conntrackSocket struct {
	fd  int
	seq uint32
}

func openConntrack() (*conntrackSocket, error) {
	fd, err := syscall.Socket(syscall.AF_NETLINK, syscall.SOCK_RAW|syscall.SOCK_CLOEXEC, syscall.NETLINK_NETFILTER)
	if err != nil {
		return nil, err
	}
	if err = syscall.Bind(fd, &syscall.SockaddrNetlink{Family: syscall.AF_NETLINK}); err != nil {
		syscall.Close(fd)
		return nil, err
	}
	timeout := syscall.NsecToTimeval(int64(150 * time.Millisecond))
	for _, option := range []int{syscall.SO_RCVTIMEO, syscall.SO_SNDTIMEO} {
		if err = syscall.SetsockoptTimeval(fd, syscall.SOL_SOCKET, option, &timeout); err != nil {
			syscall.Close(fd)
			return nil, err
		}
	}
	return &conntrackSocket{fd: fd}, nil
}

func (s *conntrackSocket) close() { syscall.Close(s.fd) }

func (s *conntrackSocket) get(t tuple) (counters, bool, error) {
	s.seq++
	req := requestFor(t, s.seq)
	if err := syscall.Sendto(s.fd, req, 0, &syscall.SockaddrNetlink{Family: syscall.AF_NETLINK}); err != nil {
		return counters{}, false, err
	}
	buf := make([]byte, 65536)
	n, sender, err := syscall.Recvfrom(s.fd, buf, 0)
	if err != nil {
		return counters{}, false, err
	}
	peer, ok := sender.(*syscall.SockaddrNetlink)
	if !ok || peer.Pid != 0 || peer.Groups != 0 {
		return counters{}, false, fmt.Errorf("unexpected netlink sender")
	}
	messages, err := syscall.ParseNetlinkMessage(buf[:n])
	if err != nil {
		return counters{}, false, err
	}
	if len(messages) != 1 || messages[0].Header.Seq != s.seq {
		return counters{}, false, fmt.Errorf("unexpected conntrack response")
	}
	msg := messages[0]
	switch msg.Header.Type {
	case syscall.NLMSG_ERROR:
		if len(msg.Data) < 4 {
			return counters{}, false, fmt.Errorf("truncated conntrack error")
		}
		code := int32(binary.NativeEndian.Uint32(msg.Data[:4]))
		if code >= 0 {
			return counters{}, false, fmt.Errorf("unexpected conntrack acknowledgement")
		}
		err = syscall.Errno(-code)
		if errors.Is(err, syscall.ENOENT) {
			return counters{}, false, nil
		}
		return counters{}, false, err
	case ctNew:
		value, valid := responseCounters(msg.Data, t)
		return value, valid, nil
	default:
		return counters{}, false, fmt.Errorf("unexpected conntrack message type")
	}
}
