# myphp-tg Push Gateway (WebPush → FCM / APNs)

极简零明文推送转发网关，解决**多账号环境隔离**与**移动端省电后台推送**之间的矛盾：

1. 每个隔离账号调用 TDLib `registerDevice(deviceTokenWebPush)` 注册一个独立的随机 URL：`https://push.yourdomain.com/push/<random-uuid>`。
2. Telegram 服务端只能看到互不关联的 WebPush URL，无法将多账号关联到同一台物理手机。
3. 推送载荷由 TDLib 端到端加密，本网关不接触账号凭据、不解密消息，仅将密文转发到设备的 FCM / APNs，App 唤醒后交由对应账号的 `TDLib::processPushNotification()` 本地解密。

## 运行

```bash
cd gateway
GATEWAY_SECRET="your-secret" \
FCM_PROJECT_ID="your-firebase-project-id" \
FCM_ACCESS_TOKEN="your-oauth2-token" \
go run main.go
```