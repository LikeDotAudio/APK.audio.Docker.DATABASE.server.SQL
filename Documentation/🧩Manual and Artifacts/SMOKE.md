# Smoke test — DATABASE.server.SQL

Is `DATABASE.server.SQL` deployed? Written by `.apk.scripts/smoke.py` from the module's own shape; what each check means is in that script's header.

← [Wiki home](../README.md)

**✅ PASS** — 7/7 checks, since 2026-10-30 12:51 EDT

| Check | Target | Result | Detail |
|---|---|---|---|
| pushed | [APK.audio.Docker.DATABASE.server.SQL](https://github.com/LikeDotAudio/APK.audio.Docker.DATABASE.server.SQL.git) | ✅ | HEAD is on origin |
| container | `Storage-Portal` | ✅ | running, healthy |
| container | `Storage-PHP` | ✅ | running, healthy |
| container | `SQL-Backup` | ✅ | running |
| container | `SQL-Node-1` | ✅ | running, healthy |
| container | `SQL-Node-2` | ⚪ | not started — opt-in profile `cluster` |
| container | `SQL-Node-3` | ⚪ | not started — opt-in profile `cluster` |
| container | `SQL-Proxy` | ✅ | running, healthy |
| container | `SQL-Schema-Init` | ✅ | one-shot, exited 0 |

Re-run: `python3 .apk.scripts/smoke.py PODS/POD.database/DATABASE.server.SQL`

<!-- smoke:sig 79cc4339746e since 2026-10-30 12:51 EDT -->
