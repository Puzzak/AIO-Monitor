# AIO-Monitor
All In One Monitoring Script [PHP]

Single-file Linux system telemetry endpoint returning JSON (`application/json`). Uses `/proc` and `/sys` directly with no external dependencies or shell `exec()` calls required.

## Output Schema
```json
{
  "netspd": { "in": 0.0, "out": 0.0 },
  "time": 1700000000.1234,
  "temp": 42.5,
  "util": 3.14,
  "memo": { "total": "16384000", "avail": "12345678" },
  "uptime": 1699990000
}
```

- `netspd`: RX/TX bytes per second. Auto-detects the default route interface (falls back to `eth0` or the active non-loopback NIC). Override with `?iface=<name>`.
- `time`: Current Unix timestamp (`microtime(true)`).
- `temp`: System temperature in °C from `/sys/class/thermal` or `/sys/class/hwmon` (`null` if unavailable).
- `util`: CPU utilization percentage (`0`–`100`).
- `memo`: `MemTotal` and `MemAvailable` in kB from `/proc/meminfo`.
- `uptime`: Boot Unix timestamp from `/proc/uptime`.
