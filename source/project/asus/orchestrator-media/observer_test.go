package main

import (
	"encoding/binary"
	"net/netip"
	"syscall"
	"testing"
)

func testTuple() tuple {
	return tuple{src: netip.MustParseAddr("192.0.2.3"), dst: netip.MustParseAddr("198.51.100.4"),
		source: 50001, dest: 443, protocol: syscall.IPPROTO_TCP}
}

func be32(value uint32) []byte {
	out := make([]byte, 4)
	binary.BigEndian.PutUint32(out, value)
	return out
}

func be64(value uint64) []byte {
	out := make([]byte, 8)
	binary.BigEndian.PutUint64(out, value)
	return out
}

func counterAttributes(kind uint16, packets, octets uint64) []byte {
	return attr(kind|nested, append(attr(counterPackets, be64(packets)), attr(counterBytes, be64(octets))...))
}

func replyFor(flow tuple, sample counters) []byte {
	family, original := tupleAttribute(flow)
	raw := append([]byte{family, 0, 0, 0}, original...)
	raw = append(raw, attr(ctID, be32(sample.id))...)
	raw = append(raw, attr(ctStatus, be32(statusConfirmed))...)
	raw = append(raw, counterAttributes(ctCountersOrig, sample.originalPackets, sample.originalBytes)...)
	raw = append(raw, counterAttributes(ctCountersRepl, sample.replyPackets, sample.replyBytes)...)
	return raw
}

func TestReadOnlyOriginalTuple(t *testing.T) {
	flow := testTuple()
	req := requestFor(flow, 9)
	if binary.NativeEndian.Uint16(req[4:6]) != ctGet ||
		binary.NativeEndian.Uint16(req[6:8]) != syscall.NLM_F_REQUEST ||
		binary.NativeEndian.Uint32(req[8:12]) != 9 {
		t.Fatal("request must be an ordinary, individual CT_GET without dump, mutation or reset flags")
	}
	fields, ok := attributes(req[syscall.NLMSG_HDRLEN+4:])
	if !ok || len(fields) != 1 || !matchesTuple(fields[ctTupleOrig], flow) {
		t.Fatal("request does not identify the original connection")
	}
	sample := counters{id: 92, originalPackets: 24, originalBytes: 3000, replyPackets: 330, replyBytes: 525000}
	raw := replyFor(flow, sample)
	got, valid := responseCounters(raw, flow)
	if !valid || got != sample {
		t.Fatalf("unexpected accounting response: %+v", got)
	}
	different := flow
	different.source++
	if _, valid = responseCounters(raw, different); valid {
		t.Fatal("reply for another connection was accepted")
	}
	if _, valid = responseCounters(append(raw, attr(ctZone, be16(5))...), flow); valid {
		t.Fatal("unexpected conntrack zone was accepted")
	}
	if _, valid = responseCounters(raw[:len(raw)-8], flow); valid {
		t.Fatal("truncated counters were accepted")
	}
}

func TestIPv6Tuple(t *testing.T) {
	flow := tuple{src: netip.MustParseAddr("2001:db8::1"), dst: netip.MustParseAddr("2001:db8::2"),
		source: 45000, dest: 443, protocol: syscall.IPPROTO_UDP}
	got, valid := responseCounters(replyFor(flow, counters{id: 3, replyPackets: 45, replyBytes: 65536}), flow)
	if !valid || got.id != 3 || got.replyBytes != 65536 {
		t.Fatal("IPv6 UDP original tuple was not recognized")
	}
}

func TestAccountingStartsAtFirstLookup(t *testing.T) {
	r := request{token: 1, flow: testTuple()}
	initial := counters{id: 8, originalPackets: 20, originalBytes: 10000, replyPackets: 1000, replyBytes: 3000000}
	a := advance(nil, r, initial)
	if a.replyBytes != 0 || a.replyPackets != 0 || a.intervals != 0 {
		t.Fatal("historic bytes were credited")
	}
	incomingOnly := initial
	incomingOnly.replyPackets += 200
	incomingOnly.replyBytes += 262144
	oneWay := advance(&a, r, incomingOnly)
	if oneWay.replyBytes != 0 || oneWay.intervals != 0 {
		t.Fatal("one-way incoming traffic was treated as confirmed progress")
	}
	s := initial
	s.replyBytes += 8192
	s.replyPackets += 4
	b := advance(&a, r, s)
	if b.replyBytes != 0 || b.intervals != 0 {
		t.Fatal("a small burst was counted as a substantial interval")
	}
	s.replyBytes += 65536
	s.replyPackets += 40
	s.originalPackets += 4
	s.originalBytes += 256
	c := advance(&b, r, s)
	d := advance(&c, r, s)
	if d.replyBytes != 65536 || d.intervals != 1 {
		t.Fatal("a period without traffic changed the observation")
	}
	s.replyBytes += 65536
	s.replyPackets += 40
	s.originalPackets += 4
	s.originalBytes += 256
	e := advance(&d, r, s)
	if e.replyBytes != 131072 || e.replyPackets != 80 || e.intervals != 2 {
		t.Fatal("two continuing delivery intervals were not observed")
	}
	s.id++
	f := advance(&e, r, s)
	if f.replyBytes != 0 || f.intervals != 0 {
		t.Fatal("a replacement conntrack entry reused the prior measurement")
	}
	s.replyPackets--
	g := advance(&f, r, s)
	if g.replyBytes != 0 || g.intervals != 0 {
		t.Fatal("counter reset did not restart observation")
	}
}

func TestRequestValidation(t *testing.T) {
	session := "nfqws2-orchestrator-media.Abc123"
	header := protocolHeader + "\t" + session + "\n"
	row := "W\t1\ttcp\tc0000203\t50001\tc6336404\t443\n"
	if values, ok := parseRequests(header+row, session); !ok || len(values) != 1 || values[0].flow != testTuple() {
		t.Fatal("valid engine request rejected")
	}
	for _, raw := range []string{
		header + row + row,
		header + "W\t1\ttcp\tc0000203\t50001\tc6336404\t80\n",
		header + "W\t1\tudp\tc0000203\t50001\t20010db8000000000000000000000002\t443\n",
		header + "W\t1\tother\tc0000203\t50001\tc6336404\t443\n",
	} {
		if _, ok := parseRequests(raw, session); ok {
			t.Fatal("ambiguous or invalid request was accepted")
		}
	}
}

func TestAlignedCountersOn32BitKernel(t *testing.T) {
	raw := append(attr(counterPad, nil), attr(counterPackets, be64(23))...)
	raw = append(raw, attr(counterPad, nil)...)
	raw = append(raw, attr(counterBytes, be64(74154))...)
	packets, octets, ok := parseCounters(raw)
	if !ok || packets != 23 || octets != 74154 {
		t.Fatal("valid repeated 64-bit alignment pads rejected")
	}
	if _, _, ok := parseCounters(append(append([]byte{}, raw...), attr(counterPackets, be64(99))...)); ok {
		t.Fatal("duplicate counter accepted")
	}
	if _, _, ok := parseCounters(append(append([]byte{}, raw...), attr(counterPad, []byte{1})...)); ok {
		t.Fatal("nonempty padding accepted")
	}
	flow := testTuple()
	sample := counters{id: 9, originalPackets: 1, originalBytes: 64, replyPackets: 40, replyBytes: 65536}
	reply := replyFor(flow, sample)
	stamp := append(attr(timestampPad, nil), attr(timestampStart, be64(41))...)
	stamp = append(stamp, attr(timestampPad, nil)...)
	reply = append(reply, attr(ctTimestamp|nested, stamp)...)
	actual, valid := responseCounters(reply, flow)
	if !valid || actual.start != 41 {
		t.Fatal("valid aligned timestamp rejected")
	}
}
