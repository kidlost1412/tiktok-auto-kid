//go:build windows

package main

import (
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"
)

// Tiến trình chạy từ runtime/php của bundle phải bị diệt; tiến trình ngoài thư mục đó thì không.
func TestKillStrayPHP(t *testing.T) {
	root := t.TempDir()
	phpDir := filepath.Join(root, "runtime", "php")
	os.MkdirAll(phpDir, 0o755)
	src, _ := os.Open(`C:\Windows\System32\PING.EXE`)
	dst, _ := os.Create(filepath.Join(phpDir, "php.exe"))
	io.Copy(dst, src)
	src.Close()
	dst.Close()

	inside := exec.Command(filepath.Join(phpDir, "php.exe"), "-n", "60", "127.0.0.1")
	outside := exec.Command(`C:\Windows\System32\PING.EXE`, "-n", "60", "127.0.0.1")
	for _, c := range []*exec.Cmd{inside, outside} {
		if err := c.Start(); err != nil {
			t.Fatal(err)
		}
	}
	defer outside.Process.Kill()
	defer inside.Process.Kill()

	killStrayPHP(root, NewLogger(io.Discard))

	done := make(chan error, 1)
	go func() { done <- inside.Wait() }()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("php.exe của bundle chưa bị diệt")
	}
	if procImagePath(outside.Process.Pid) == "" {
		t.Fatal("tiến trình ngoài bundle bị diệt nhầm")
	}
}
