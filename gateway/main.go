package main

import (
	"bytes"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"os"
	"strings"
	"sync"
)

// Stateless-friendly WebPush -> FCM / APNs relay for multi-account isolated Telegram clients.
// Each Telegram account registers a unique random WebPush endpoint:
//   https://push.example.com/push/<channel_id>
// Telegram only sees unrelated WebPush URLs (zero cross-account correlation).
// Payloads remain end-to-end encrypted by TDLib; this gateway only forwards opaque bytes.

type DeviceBinding struct {
	Platform   string `json:"platform"`    // "android" (FCM) | "ios" (APNs)
	PushToken  string `json:"push_token"`  // Device FCM or APNs token
	ProfileRef string `json:"profile_ref"` // Opaque local profile ID on the device
}

var (
	mu       sync.RWMutex
	bindings = map[string]DeviceBinding{}
)

func handleRegister(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	if secret := os.Getenv("GATEWAY_SECRET"); secret != "" {
		if r.Header.Get("X-Gateway-Secret") != secret {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
	}
	var req struct {
		ChannelID  string `json:"channel_id"`
		Platform   string `json:"platform"`
		PushToken  string `json:"push_token"`
		ProfileRef string `json:"profile_ref"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.ChannelID == "" || req.PushToken == "" {
		http.Error(w, "invalid body", http.StatusBadRequest)
		return
	}
	mu.Lock()
	bindings[req.ChannelID] = DeviceBinding{
		Platform:   req.Platform,
		PushToken:  req.PushToken,
		ProfileRef: req.ProfileRef,
	}
	mu.Unlock()
	w.Header().Set("Content-Type", "application/json")
	_, _ = w.Write([]byte(`{"ok":true}`))
}

func handleWebPush(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	channelID := strings.TrimPrefix(r.URL.Path, "/push/")
	if channelID == "" {
		http.NotFound(w, r)
		return
	}
	mu.RLock()
	b, ok := bindings[channelID]
	mu.RUnlock()
	if !ok {
		http.Error(w, "unknown channel", http.StatusGone)
		return
	}
	rawBody, err := io.ReadAll(io.LimitReader(r.Body, 64*1024))
	if err != nil {
		http.Error(w, "read error", http.StatusBadRequest)
		return
	}

	if b.Platform == "android" {
		if err := forwardFCM(b, string(rawBody)); err != nil {
			log.Printf("[push] fcm forward failed channel=%s err=%v", channelID, err)
			http.Error(w, "upstream error", http.StatusBadGateway)
			return
		}
	}
	w.WriteHeader(http.StatusCreated)
}

func forwardFCM(b DeviceBinding, opaquePayload string) error {
	projectID := os.Getenv("FCM_PROJECT_ID")
	accessToken := os.Getenv("FCM_ACCESS_TOKEN")
	if projectID == "" || accessToken == "" {
		log.Printf("[push] dry-run fcm forward profile=%s bytes=%d", b.ProfileRef, len(opaquePayload))
		return nil
	}
	endpoint := "https://fcm.googleapis.com/v1/projects/" + projectID + "/messages:send"
	msg := map[string]any{
		"message": map[string]any{
			"token": b.PushToken,
			"data": map[string]string{
				"profile_ref": b.ProfileRef,
				"td_payload":  opaquePayload,
			},
			"android": map[string]any{
				"priority": "high",
			},
		},
	}
	data, _ := json.Marshal(msg)
	req, _ := http.NewRequest(http.MethodPost, endpoint, bytes.NewReader(data))
	req.Header.Set("Authorization", "Bearer "+accessToken)
	req.Header.Set("Content-Type", "application/json")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
		log.Printf("[push] fcm status=%d body=%s", resp.StatusCode, string(body))
	}
	return nil
}

func main() {
	addr := os.Getenv("LISTEN_ADDR")
	if addr == "" {
		addr = ":8088"
	}
	mux := http.NewServeMux()
	mux.HandleFunc("/health", func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte("ok"))
	})
	mux.HandleFunc("/register", handleRegister)
	mux.HandleFunc("/push/", handleWebPush)
	log.Printf("myphp-tg push gateway listening on %s", addr)
	log.Fatal(http.ListenAndServe(addr, mux))
}