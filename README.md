# myphp-tg

基于 MyPHP（原生 GPU 声明式 UI + `ext-ffi`）与官方 TDLib 构建的多账号隔离 Telegram 客户端，支持每个账号独立代理 IP（SOCKS5 / HTTP / MTProto）、独立设备指纹、独立本地存储和按账号配置的 AI 助手（实时翻译 / 回复建议 / 自动回复）。

## 编译 Android 原生库 (`libtdjson.so`)

```bash
./scripts/build-tdlib-android.sh
```

编译完成后，`android/jniLibs/arm64-v8a/libtdjson.so`（16KB 页对齐 + `-Os`/`--gc-sections`/`--strip-all` 瘦身）会在 `myphp run -d android` 或 `myphp build -platform android/arm64` 时自动打进 APK。