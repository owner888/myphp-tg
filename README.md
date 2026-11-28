# myphp-tg

基于 MyPHP（原生 GPU 声明式 UI + `ext-ffi`）构建的多账号隔离 Telegram 客户端，支持每个账号独立代理 IP（含 VLESS / VMess / Trojan / Shadowsocks / Hysteria2 等进阶协议）与独立设备参数，先做 Android，后续扩展 iOS。

## 目录结构

```
myphp-tg/
├── myphp.json                      # MyPHP 应用配置（exclude 排除了 native/scripts/gateway）
├── app.php / view.php / boot.php   # 应用入口与声明式根视图
├── android/jniLibs/arm64-v8a/      # Android 原生库输出目录（myphp 自动打进 APK）
│   ├── libtdjson.so                # TDLib (MTProto 2.0)
│   └── libsingbox.so               # sing-box 进阶代理内核
├── native/
│   └── singbox/                    # Go c-shared 封装（暴露 singbox_* C FFI 接口）
├── scripts/
│   ├── build-native-android.sh     # 一键编译入口：[all|singbox|tdlib]
│   ├── build-singbox-android.sh    # 编译 Android arm64-v8a libsingbox.so（16KB 对齐）
│   └── build-tdlib-android.sh      # 编译 Android arm64-v8a libtdjson.so（16KB 对齐）
├── src/
│   ├── Td/                         # TDLib FFI 封装与多 client_id 调度
│   ├── Proxy/                      # sing-box FFI 封装与按账号分端口路由
│   ├── Profile/                    # 多账号隔离配置（独立 db/files、设备指纹、代理节点）
│   └── Views/                      # SwiftUI 风格声明式界面
├── gateway/                        # 预留：WebPush -> FCM/APNs 轻量化推送转发网关
└── tests/                          # Headless UI & 单元测试
```

## 编译 Android 原生库

前置依赖：Android NDK（已设置 `ANDROID_NDK_HOME` 或安装在默认 SDK 路径）、`go`、`cmake`、`gperf`。

```bash
# 仅编译 sing-box 代理内核（快，约 10-30 秒）
./scripts/build-native-android.sh singbox

# 仅编译 TDLib（首次含 OpenSSL + TDLib，需 5-15 分钟，之后复用缓存）
./scripts/build-native-android.sh tdlib

# 一次性全部编译
./scripts/build-native-android.sh all
```

编译完成后，`android/jniLibs/arm64-v8a/` 下会生成 16KB 页对齐的 `libsingbox.so` 与 `libtdjson.so`，执行 `myphp run -d android` 或 `myphp build -platform android/arm64` 时会自动打包进 APK。