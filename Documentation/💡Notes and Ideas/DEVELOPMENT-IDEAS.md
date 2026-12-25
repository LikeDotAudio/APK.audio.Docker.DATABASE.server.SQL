# Development ideas: DATABASE.server.SQL

Directions that the code and history show. Roadmap items live only in the APK.audio root `roadmap.htm`.

- **Views are the public shape.** A reader lists `?kind=view`, so tables can change.
- **Mirrors, not copies.** The capture schema has MariaDB, PostgreSQL and SQL Server mirrors; caller-made UUIDv7 keys keep them comparable.
- **A tier for the static site.** The APK:API exists because the public site is static files and cannot proxy a WebSocket.
- **IFC as the core data.** The model archive keeps immutable versions of each project (owner, 2026-11-06, `SRC/nginx.conf`).
- **The file store as a hand-off.** Workers (sample conversion, voice, singer, YouTube audio) leave results there for one day.
- **Tighter in-network writes.** `PRINCIPLES.md` describes a per-worker token as the way to remove the in-network exception.
