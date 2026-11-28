package main

/*
#include <stdlib.h>
*/
import "C"

import (
	"context"
	"sync"
	"unsafe"

	box "github.com/sagernet/sing-box"
	CConst "github.com/sagernet/sing-box/constant"
	"github.com/sagernet/sing-box/include"
	"github.com/sagernet/sing-box/option"
	"github.com/sagernet/sing/common/json"
)

var (
	mu           sync.Mutex
	instance     *box.Box
	cancelFn     context.CancelFunc
	lastErrCStr  *C.char
	versionCStr  *C.char
)

func setLastError(err error) {
	if lastErrCStr != nil {
		C.free(unsafe.Pointer(lastErrCStr))
		lastErrCStr = nil
	}
	if err != nil {
		lastErrCStr = C.CString(err.Error())
	}
}

func stopLocked() {
	if instance != nil {
		_ = instance.Close()
		instance = nil
	}
	if cancelFn != nil {
		cancelFn()
		cancelFn = nil
	}
}

func startLocked(configJSON string) error {
	ctx, cancel := context.WithCancel(include.Context(context.Background()))
	opts, err := json.UnmarshalExtendedContext[option.Options](ctx, []byte(configJSON))
	if err != nil {
		cancel()
		return err
	}
	b, err := box.New(box.Options{
		Context: ctx,
		Options: opts,
	})
	if err != nil {
		cancel()
		return err
	}
	if err := b.Start(); err != nil {
		_ = b.Close()
		cancel()
		return err
	}
	instance = b
	cancelFn = cancel
	return nil
}

//export singbox_start
func singbox_start(configJSON *C.char) C.int {
	mu.Lock()
	defer mu.Unlock()
	stopLocked()
	if err := startLocked(C.GoString(configJSON)); err != nil {
		setLastError(err)
		return -1
	}
	setLastError(nil)
	return 0
}

//export singbox_reload
func singbox_reload(configJSON *C.char) C.int {
	return singbox_start(configJSON)
}

//export singbox_stop
func singbox_stop() C.int {
	mu.Lock()
	defer mu.Unlock()
	stopLocked()
	setLastError(nil)
	return 0
}

//export singbox_is_running
func singbox_is_running() C.int {
	mu.Lock()
	defer mu.Unlock()
	if instance != nil {
		return 1
	}
	return 0
}

//export singbox_last_error
func singbox_last_error() *C.char {
	mu.Lock()
	defer mu.Unlock()
	return lastErrCStr
}

//export singbox_version
func singbox_version() *C.char {
	mu.Lock()
	defer mu.Unlock()
	if versionCStr == nil {
		versionCStr = C.CString(CConst.Version)
	}
	return versionCStr
}

func main() {}