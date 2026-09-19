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
COPY APK:PODS/POD:APK_THIN/APK:web:Frontend-Assets/SRC/index.html /usr/share/nginx/html/index.html

# THE PORTAL OWN STATUS URL, at /status.html — a root document, not a tree, and
# the RUN at the foot of this file writes the status.json it reads.
# WHY THE CONTAINER NEEDS ONE: of the six containers this ecosystem mounts,
# exactly one had an address that answered "are you well". nginx answers "are
# you there", and 200 over a tree copied out of a three-week-old build is that
# same 200. The page states which build.
# With the launcher now: SRC/launcher/status.html.
COPY APK:PODS/POD:APK_THIN/APK:web:Frontend-Assets/SRC/launcher/status.html /usr/share/nginx/html/status.html

COPY README.md /usr/share/nginx/html/README.md
# ARCHITECTURE.md and the audits live in here now. The reorg renamed
# Documentation/ to APK:Documentation/ and this was the one line that did not
# follow, so every full check failed the build and wrote validated: false. The
# served path carries the repo name too, like the two COPYs below — a third
# convention here is how the next link written against it goes stale.
COPY APK:Documentation/ /usr/share/nginx/html/APK:Documentation/
# index.html only link is ./APK%3AOS/index.html — without this the portal serves
# a landing page whose one navigation target 404s.
COPY APK:PODS/POD:APK_THIN/APK:OS/ /usr/share/nginx/html/APK:OS/
# Successor to the old `COPY apps/` — the application trees were renamed.
COPY APK:PODS/POD:APK_THIN/APK:web:Frontend-Assets/SRC/APK:FrontEnd/ /usr/share/nginx/html/APK:FrontEnd/
COPY APK:PODS/POD:APK_THICK/APK:BareMetal/SRC/ /usr/share/nginx/html/APK:BareMetal/

# The Soft Apps the desktop tiles open. Without this the portal is a shell whose
# applications are all one HTTP 404 away: 48 files under APK:OS reach into this
# tree and exactly one of them checks what registered and says so. The other
# forty-seven fail silently, because a script that 404s does not throw — it just
# never runs.
# WHOLE TREE, AND THE SIZE ARGUMENT AGAINST IT IS ANSWERED: on disk APK:Softapps
# is 2.4 GB, but under the repo-root .dockerignore rules that already apply
# (**/node_modules 643 MB, **/target 228 MB, **/scrapes 342 MB, plus
# __pycache__/.venv/*.log) what reaches the daemon is 634 MB. The
# enumerated-allowlist option was not taken: a hand-maintained list of 48 files
# targets is the staleness whole-directory COPY exists to avoid.
COPY APK:PODS/POD:APK_THIN/APK:Softapps/ /usr/share/nginx/html/APK:Softapps/
# ⚠️ `APK:Docktor`, WITH THE PREFIX. This line said `APK:PODS/Docktor` — a
# directory that does not exist — so the whole SQL/portal stack failed its build
# on `"/APK:PODS/Docktor/SRC/manager/web": not found`, AFTER copying 634 MB of
# context. The tool's own folder is the one path in this file that is not under
# a POD:, which is exactly why it was the one that got missed.
COPY APK:PODS/APK:Docktor/SRC/manager/web/ /usr/share/nginx/html/manager/

# Legacy route aliases for Nginx static serving (/FrontEnd, /engine, /BareMetal, /Documentation)
RUN ln -s /usr/share/nginx/html/APK:FrontEnd /usr/share/nginx/html/FrontEnd && \
    ln -s /usr/share/nginx/html/APK:FrontEnd /usr/share/nginx/html/engine && \
    ln -s /usr/share/nginx/html/APK:BareMetal /usr/share/nginx/html/BareMetal && \
    ln -s /usr/share/nginx/html/APK:Documentation /usr/share/nginx/html/Documentation

# The site config, replacing the stock one. It carries `Cache-Control: no-cache`
# and that is the whole reason it exists — the shell is unhashed plain files, so
# without it the browser holds modules for hours by heuristic and runs functions
# that were deleted. The file's own header states the case; do not drop this COPY
# to "use the default", because the default is what the failure was.
# JSON-array form, and it has to be: this is the first COPY whose SOURCE
# contains a space, and the shell form does not accept one — quoting fails the
# parse outright with "unexpected end of statement while looking for matching
# double-quote", because the parser splits on whitespace before it considers
# the quotes.
COPY ["APK:PODS/POD:database/DATABASE:server:SQL/SRC/nginx.conf", "/etc/nginx/conf.d/default.conf"]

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
# symlinks (FrontEnd, engine, BareMetal, Documentation are aliases), take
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
