package main

import (
	"bytes"
	"io"
	"net"
	"os"
	"syscall"
	"testing"
	"time"
)

func liveCounter(t *testing.T, socket *conntrackSocket, flow tuple) counters {
	t.Helper()
	value, found, err := socket.get(flow)
	if err != nil || !found {
		t.Fatalf("kernel conntrack entry unavailable: found=%v err=%v", found, err)
	}
	return value
}

func TestLiveConntrackRoundtrip(t *testing.T) {
	if os.Getenv("NFQWS_CONNTRACK_LIVE") != "1" {
		t.Skip("run only in an authorized Linux router or isolated netfilter lab")
	}
	if os.Geteuid() != 0 {
		t.Fatal("live kernel lookup requires the service administrator")
	}
	socket, err := openConntrack()
	if err != nil {
		t.Fatal(err)
	}
	defer socket.close()
	t.Run("tcp", func(t *testing.T) {
		listener, err := net.ListenTCP("tcp4", &net.TCPAddr{IP: net.IPv4(127, 0, 0, 1)})
		if err != nil {
			t.Fatal(err)
		}
		defer listener.Close()
		client, err := net.DialTCP("tcp4", nil, listener.Addr().(*net.TCPAddr))
		if err != nil {
			t.Fatal(err)
		}
		defer client.Close()
		server, err := listener.AcceptTCP()
		if err != nil {
			t.Fatal(err)
		}
		defer server.Close()
		client.SetDeadline(time.Now().Add(4 * time.Second))
		server.SetDeadline(time.Now().Add(4 * time.Second))
		local, remote := client.LocalAddr().(*net.TCPAddr).AddrPort(), client.RemoteAddr().(*net.TCPAddr).AddrPort()
		flow := tuple{src: local.Addr().Unmap(), dst: remote.Addr().Unmap(),
			source: local.Port(), dest: remote.Port(), protocol: syscall.IPPROTO_TCP}
		before := liveCounter(t, socket, flow)
		payload := bytes.Repeat([]byte{0x5a}, 262144)
		done := make(chan error, 1)
		go func() { _, err := server.Write(payload); done <- err }()
		buffer := make([]byte, len(payload))
		if _, err := io.ReadFull(client, buffer); err != nil || !bytes.Equal(buffer, payload) {
			t.Fatalf("TCP fixture did not deliver the expected bytes: %v", err)
		}
		if err := <-done; err != nil {
			t.Fatal(err)
		}
		after := liveCounter(t, socket, flow)
		if after.id != before.id || after.replyBytes < before.replyBytes+uint64(len(payload)) ||
			after.replyPackets <= before.replyPackets || after.originalPackets <= before.originalPackets {
			t.Fatal("TCP accounting did not track the same connection in both directions")
		}
	})
	t.Run("udp", func(t *testing.T) {
		server, err := net.ListenUDP("udp4", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
		if err != nil {
			t.Fatal(err)
		}
		defer server.Close()
		client, err := net.DialUDP("udp4", nil, server.LocalAddr().(*net.UDPAddr))
		if err != nil {
			t.Fatal(err)
		}
		defer client.Close()
		client.SetDeadline(time.Now().Add(4 * time.Second))
		server.SetDeadline(time.Now().Add(4 * time.Second))
		local, remote := client.LocalAddr().(*net.UDPAddr).AddrPort(), client.RemoteAddr().(*net.UDPAddr).AddrPort()
		flow := tuple{src: local.Addr().Unmap(), dst: remote.Addr().Unmap(),
			source: local.Port(), dest: remote.Port(), protocol: syscall.IPPROTO_UDP}
		payload := bytes.Repeat([]byte{0x5b}, 1200)
		buffer := make([]byte, len(payload))
		if _, err = client.Write(payload); err != nil {
			t.Fatal(err)
		}
		_, peer, err := server.ReadFromUDP(buffer)
		if err != nil {
			t.Fatal(err)
		}
		before := liveCounter(t, socket, flow)
		for index := 0; index < 32; index++ {
			if _, err = server.WriteToUDP(payload, peer); err != nil {
				t.Fatal(err)
			}
			if n, err := client.Read(buffer); err != nil || n != len(payload) {
				t.Fatalf("UDP fixture did not deliver a datagram: %v", err)
			}
			if _, err = client.Write(payload[:64]); err != nil {
				t.Fatal(err)
			}
			if _, _, err = server.ReadFromUDP(buffer); err != nil {
				t.Fatal(err)
			}
		}
		after := liveCounter(t, socket, flow)
		if after.id != before.id || after.replyPackets < before.replyPackets+32 ||
			after.replyBytes < before.replyBytes+32*uint64(len(payload)) || after.originalPackets < before.originalPackets+32 {
			t.Fatal("UDP accounting did not distinguish original and reply traffic")
		}
	})
}
