# Root Dockerfile for the APK.audio ecosystem portal (nginx over static trees).
#   docker compose -f 'APK:PODS/Server:Storage:SQL database/Docker/docker-compose.yml' up
# ⚠️ The build context is the REPO ROOT (`context: ../..`), so every COPY below
#    is repo-root-relative. The context trim could not move here with the rest of
#    the docker config: docker reads it as <context>/.dockerignore, so it stays
#    at the repo root.
FROM nginx:alpine

LABEL maintainer="Anthony P. Kuzub <4483@apkaudio.com>"
LABEL description="APK.audio — Master Suite & Ecosystem Portal Container"

# The root landing page, documentation and applications, as WHOLE top-level
# directories rather than named files: the previous version copied three named
# paths, all three moved during the reorganisation, and each failed the build
# outright once it was gone. A COPY of a directory that still exists survives a
# file being filed inside it.
# `…/SRC/index.html`, not `index.html`: the landing page left the repo root on
# 2026-09-03 and this line did not follow it, so the stack came down and did not
# come back up. The page is a redirect into ./APK%3AOS/index.html, which the COPY
# below puts at the same level, so it must land at the html ROOT.
# The WebPortal repository is APK:web:Frontend-Assets now, its content under SRC/.
COPY PODS/POD.THIN/WEB.Frontend-Assets/SRC/index.html /usr/share/nginx/html/index.html

# THE PORTAL OWN STATUS URL, at /status.html — a root document, not a tree, and
# the RUN at the foot of this file writes the status.json it reads.
# WHY THE CONTAINER NEEDS ONE: of the six containers this ecosystem mounts,
# exactly one had an address that answered "are you well". nginx answers "are
# you there", and 200 over a tree copied out of a three-week-old build is that
# same 200. The page states which build.
# With the launcher now: SRC/launcher/status.html.
COPY PODS/POD.THIN/WEB.Frontend-Assets/SRC/launcher/status.html /usr/share/nginx/html/status.html

COPY README.md /usr/share/nginx/html/README.md
# THE WIKI, TRIMMED BY THE ROOT .dockerignore: Documentation/LOGS (the
# apk-audio-logs bind), Documentation/STORAGE (DockTor run state) and every
# .py beside the pages never reach this layer — run residue and source are not
# pages (LOOSE-database-server-sql-storageportal-still-copys). This is still the
# only image that carries the wiki, so a docs edit is still a rebuild of this one
# — or none, with the opt-in Docker/docker-compose.live.yml overlay, which binds
# the checkout's Documentation/ read-only over this COPY.
COPY Documentation/ /usr/share/nginx/html/Documentation/
# NO OS/ AND NO Softapps/ IN THIS IMAGE (PLAN-3421.01). index.html's one link
# is ./APK%3AOS/index.html, and SRC/nginx.conf proxies /APK:OS/, /OS/,
# /APK:Softapps/ and /Softapps/ to web-static (WEB.Frontend-Assets), the one
# image that carries both trees. A copy here was a second photograph of them,
# stale whenever only web-static was rebuilt.
# NO FrontEnd/ AND NO BareMetal/ EITHER (LOOSE-storage-portal-copies).
# FrontEnd is web-static's too, so nginx.conf proxies /FrontEnd/, /APK:FrontEnd/
# and /engine/ there, for the reason OS and Softapps are proxied. BareMetal's
# SRC/ is the node's Rust and Python source and no page addresses it: source is
# not a page (PLAN-3422.01), and an autoindexed copy of it only served 31 .py
# files as text from a photograph of the node.

COPY PODS/POD.manager/MANAGER.Docktor/SRC/manager/web/ /usr/share/nginx/html/manager/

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
