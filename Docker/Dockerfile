# Root Dockerfile for the APK.audio ecosystem portal (nginx over static trees).
#   docker compose -f 'APK:PODS/Server:Storage:SQL database/Docker/docker-compose.yml' up
# ⚠️ The build context is the REPO ROOT (`context: ../..`), so every COPY below
#    is repo-root-relative. The context trim could not move here with the rest of
#    the docker config: docker reads it as <context>/.dockerignore, so it stays
#    at the repo root.
FROM nginx:alpine

LABEL maintainer="Anthony P. Kuzub <4483@apkaudio.com>"
LABEL description="APK.audio — Master Suite & Ecosystem Portal Container"

# NO SIBLING REPOSITORY'S FILES IN THIS IMAGE (audit 2026-10-30), following
# PLAN-3421.01's OS/Softapps move:
#   · THE LANDING PAGE (/) is nginx.conf's `location = /` redirect into
#     /APK%3AOS/index.html — exactly what WEB.Frontend-Assets/SRC/index.html did
#     with a meta refresh, without a copy of that file.
#   · /status.html is THIS image's own page (SRC/portal/status.html, moved here
#     from Frontend-Assets' launcher/): it reads the status.json written below
#     and describes nothing else.
#   · /manager/ is NOT DockTor's web any more: a static photograph of it could
#     only 404 on its own /manager/api/ calls here, and DockTor (docker.sock,
#     loopback 8765) is never served from a port with no door — nginx.conf
#     answers /manager* with a 404 that says where DockTor is, as the gateway does.
COPY ["PODS/POD.database/DATABASE.server.SQL/SRC/portal/status.html", "/usr/share/nginx/html/status.html"]

# KEPT BY DESIGN: the root README.md and Documentation/ — THE WIKI. This is the
# one image that serves it (no other server holds the monorepo's docs), and it is
# the monorepo's own content, not a sibling module's product. Trimmed by the
# root .dockerignore: Documentation/LOGS (the apk-audio-logs bind),
# Documentation/STORAGE (DockTor run state) and every .py beside the pages never
# reach this layer (LOOSE-database-server-sql-storageportal-still-copys). A docs
# edit is a rebuild of this image — or none, with the opt-in
# Docker/docker-compose.live.yml overlay, which binds the checkout's
# Documentation/ read-only over this COPY.
COPY README.md /usr/share/nginx/html/README.md
COPY Documentation/ /usr/share/nginx/html/Documentation/
# NO OS/ AND NO Softapps/ IN THIS IMAGE (PLAN-3421.01). SRC/nginx.conf proxies
# /APK:OS/, /OS/, /APK:Softapps/ and /Softapps/ to web-static
# (WEB.Frontend-Assets), the one image that carries both trees.
# NO FrontEnd/ AND NO BareMetal/ EITHER (LOOSE-storage-portal-copies).
# FrontEnd is web-static's too, so nginx.conf proxies /FrontEnd/, /APK:FrontEnd/
# and /engine/ there. BareMetal's SRC/ is the node's source and no page
# addresses it: source is not a page (PLAN-3422.01).

# Route aliases for Nginx static serving
RUN ln -s /usr/share/nginx/html/Documentation /usr/share/nginx/html/APK:Documentation && \
    mkdir /usr/share/nginx/html/OS /usr/share/nginx/html/Softapps /usr/share/nginx/html/FrontEnd && \
    ln -s /usr/share/nginx/html/FrontEnd /usr/share/nginx/html/APK:FrontEnd && \
    ln -s /usr/share/nginx/html/FrontEnd /usr/share/nginx/html/engine && \
    ln -s /usr/share/nginx/html/OS /usr/share/nginx/html/APK:OS && \
    ln -s /usr/share/nginx/html/Softapps /usr/share/nginx/html/APK:Softapps

# OS/, Softapps/ AND FrontEnd/ ABOVE ARE EMPTY ON PURPOSE: placeholders, never served —
# nginx.conf's proxy locations answer every path under them. They exist so the
# two readers that list this html root by directory (the status.json RUN below
# and the manager's apps.sh) still name both trees, and probe them through the
# proxy, which is where they really are.

# THE FILE STORE (/api/files/, owner's decision 2026-10-30: SampleConversion's
# audio moves by URL through here). Its data is the named volume mounted at
# /srv/apk-files (compose); the folder is created HERE, owned by nginx, so a
# fresh volume is seeded with that ownership and the worker process can write.
# `.tmp` is the upload staging dir on the same filesystem (an atomic rename);
# no stored path may start with a dot, so it is never served.
# The start script writes who may PUT without a credential (the in-network
# subnets) and the gateway's credential; the two files shipped here are the
# LOCKED defaults (nobody may write) in case it does not run.
RUN mkdir -p /srv/apk-files/.tmp /etc/nginx/apk \
 && chown -R nginx:nginx /srv/apk-files \
 && printf 'geo $file_store_writer {\n    default 0;\n}\n' > /etc/nginx/conf.d/00-apk-file-store-writers.conf \
 && echo 'apk:!' > /etc/nginx/apk/gateway.htpasswd
COPY ["PODS/POD.database/DATABASE.server.SQL/SRC/portal/file-store/40-apk-file-store.sh", "/docker-entrypoint.d/40-apk-file-store.sh"]
# …and its RETENTION: a background loop that deletes sample_conversion/ files
# older than APK_FILES_RETENTION_HOURS (default 24, 0 = keep forever).
COPY ["PODS/POD.database/DATABASE.server.SQL/SRC/portal/file-store/50-apk-file-retention.sh", "/docker-entrypoint.d/50-apk-file-retention.sh"]

# The site config, replacing the stock one. It carries `Cache-Control: no-cache`
COPY ["PODS/POD.database/DATABASE.server.SQL/SRC/nginx.conf", "/etc/nginx/conf.d/default.conf"]

# WHEN THIS IMAGE WAS BUILT, so the app plane can say so.
# APK:OS reaches this image by COPY, so the tree nginx serves is a photograph of
# the repository at build time. That is what a release artifact is; the problem
# was what got SAID about it — apps.sh fetched /APK:OS/ and reported
# `running · HTTP 200`, which is equally true of a shell built at any point in
# the past, so "why can I not see my change" was a question the card had room to
# answer and did not.
# BUILD TIME, NOT A COMMIT: a git SHA would arrive as a build ARG and be
# "unknown" on every build where nobody exported it, and a stamp that lies by
# omission is worse than no stamp. The clock is always available and answers the
# question actually asked.
# LAYER CACHING IS THE FEATURE HERE: this RUN sits below every COPY, so it
# re-executes exactly when the content above it changed, and a cached stamp is
# reporting a genuinely unchanged image.
RUN date -u '+%Y-%m-%d %H:%M:%SZ' > /usr/share/nginx/html/.build-stamp

# THE SAME STAMP, MACHINE-READABLE, plus the tree set as it was at build time.
# TWO FILES AND NOT ONE, because they have two readers: .build-stamp is read by
# `docker exec cat` from apps.sh and is a bare line on purpose, while
# status.json is fetched by a BROWSER from /status.html, which cannot exec into
# anything and cannot list a directory — so the tree set has to be written down
# here, at the only moment something with a shell can see it.
# THE TREE RULE IS THE ONE apps.sh ALREADY USES and has to stay identical, or
# the status page and the manager disagree about what this image serves: skip
# symlinks (APK:FrontEnd, engine, APK:Documentation are aliases), take
# directories only, APK:OS first because it is the desktop.
# ISO-8601 WITH A Z, not the human stamp above: the page subtracts it from the
# clock, and `2026-09-05 00:33:05Z` does not parse in a browser. Both come from
# one `date` call so they cannot disagree.
# ⚠️ EVERY TEST IS AN `if`, and none is `[ … ] && continue`: under set -e a
#    two-part list whose first half is false RETURNS false, so the shell exits —
#    on the first tree that is not a symlink, which is every one of them. The
#    build then fails at the last layer with no output.
RUN set -eu; \
    cd /usr/share/nginx/html; \
    built="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"; \
    trees=""; \
    for d in */; do \
        d="${d%/}"; \
        if [ -L "$d" ]; then continue; fi; \
        if [ ! -d "$d" ]; then continue; fi; \
        if [ "$d" = "APK:OS" ]; then continue; fi; \
        trees="$trees, \"$d\""; \
    done; \
    if [ -d "APK:OS" ] && [ ! -L "APK:OS" ]; then \
        trees="\"APK:OS\"$trees"; \
    else \
        trees="${trees#, }"; \
    fi; \
    printf '{\n  "builtAt": "%s",\n  "trees": [%s]\n}\n' "$built" "$trees" \
        > status.json

EXPOSE 80

CMD ["nginx", "-g", "daemon off;"]
