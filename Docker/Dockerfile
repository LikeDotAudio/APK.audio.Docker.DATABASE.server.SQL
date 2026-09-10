# Root Dockerfile for APK.audio Ecosystem Portal
#
#   docker compose -f 'APK:DOCKERS/Server:Storage:SQL database/Docker/docker-compose.yml' up
#
# The build context is the REPO ROOT (`context: ../..` in the compose file), not
# this directory — every COPY below is repo-root-relative. The context trim is
# the one piece of docker config that could NOT move here with the rest: Docker
# reads it as `<context>/.dockerignore`, so it stays at the repo root. See the
# header of /.dockerignore for why the BuildKit alternative does not apply.
FROM nginx:alpine

LABEL maintainer="Anthony P. Kuzub <4483@apkaudio.com>"
LABEL description="APK.audio — Master Suite & Ecosystem Portal Container"

# Copy root portal landing page, documentation, & applications.
#
# These are deliberately whole top-level directories rather than named files.
# The previous version copied `ARCHITECTURE.md` and `Audit/` from the repo root
# and `apps/` for the applications; all three were moved during the repo
# reorganisation and each one failed the build outright once it was gone. A
# `COPY` of a directory that still exists survives a file being filed inside it.
#
# `APK:DOCKERS/APK:audio:WebPortal/SRC/index.html`, not `index.html`. The landing page left the
# repo root on 2026-09-03 (3300b02f) to sit beside the image that serves it,
# and this line did not follow it — a COPY of a file that moved is a hard
# build failure, so the stack came down and did not come back up. The page is
# a redirect into ./APK%3AOS/index.html, which the COPY below puts at the same
# level, so it must land at the html ROOT and not under a folder.
COPY APK:DOCKERS/APK:audio:WebPortal/SRC/index.html /usr/share/nginx/html/index.html

# THE PORTAL'S OWN STATUS URL, at /status.html. Beside index.html and for the
# same reason: it is a root document, not a tree, and the RUN at the foot of
# this file writes the status.json it reads.
#
# WHY THE CONTAINER NEEDS ONE. Of the six containers this ecosystem mounts,
# exactly one had an address that answered "are you well" -- the BareMetal
# node's supervisor. nginx answers "are you there", and 200 over a tree copied
# out of a three-week-old build is that same 200. The page states which build.
COPY APK:DOCKERS/APK:audio:WebPortal/SRC/status.html /usr/share/nginx/html/status.html

COPY README.md /usr/share/nginx/html/README.md
# ARCHITECTURE.md and the audits both live in here now. The monorepo reorg
# renamed `Documentation/` to `APK:Documentation/` and this line was the one of
# the three below that did not follow it, so every full check failed the build
# and wrote `validated: false`. The served path carries the repo name too, the
# same way the two COPYs below do - a third convention here is how the next
# link written against it goes stale.
COPY APK:Documentation/ /usr/share/nginx/html/APK:Documentation/
# index.html's only link is ./APK%3AOS/index.html — without this the portal
# serves a landing page whose one navigation target 404s.
COPY APK:DOCKERS/APK:audio:WebPortal/SRC/APK:OS/ /usr/share/nginx/html/APK:OS/
# Successor to the old `COPY apps/` — the application trees were renamed.
COPY APK:DOCKERS/APK:audio:WebPortal/SRC/APK:FrontEnd/ /usr/share/nginx/html/APK:FrontEnd/
COPY APK:DOCKERS/APK:BareMetal/SRC/ /usr/share/nginx/html/APK:BareMetal/

# The Soft Apps the desktop tiles open. Without this the portal is a shell whose
# applications are all one HTTP 404 away: 48 files under APK:OS reach into this
# tree, across nearly every display folder, and exactly one of them —
# `Mixer/dsp/load-sampler-dsp.js` — checks what registered and says so. The
# other forty-seven fail silently, because a script that 404s does not throw,
# it just never runs. The sibling orchestrator image has carried this line since
# it was written; this one was built to the same brief and never got it.
#
# WHOLE TREE, AND THE SIZE ARGUMENT AGAINST IT IS ALREADY ANSWERED. On disk
# APK:Softapps is 2.4 GB, which is why this was deferred as a size decision
# rather than a typo. Measured 2026-09-04: under the rules the repo-root
# /.dockerignore ALREADY applies — `**/node_modules` (643 MB), `**/target`
# (228 MB), `**/scrapes` (342 MB), plus __pycache__/.venv/*.log — what actually
# reaches the daemon is 634 MB. The trim was built for the wire and it happens
# to settle the image too, so the enumerated-allowlist option was not taken:
# a hand-maintained list of 48 files' targets is the staleness that whole-
# directory COPY exists to avoid, and it is the thing this Dockerfile's own
# header argues against three COPYs above. PLAN-308.01.
COPY APK:DOCKERS/APK:audio:WebPortal/SRC/APK:Softapps/ /usr/share/nginx/html/APK:Softapps/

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
# JSON-array form, and it has to be. This is the first COPY in the file whose
# SOURCE contains a space, and the shell form does not accept one: quoting it
# fails the parse outright with `unexpected end of statement while looking for
# matching double-quote`, because the Dockerfile parser splits on whitespace
# before it ever considers the quotes. Same family as the colon cases in
# CLAUDE.md §1 — the path is correct and the tool reads it wrong.
COPY ["APK:DOCKERS/Server:Storage:SQL database/SRC/nginx.conf", "/etc/nginx/conf.d/default.conf"]

# WHEN THIS IMAGE WAS BUILT, so the app plane can say so.
#
# APK:OS reaches this image by COPY, not by bind mount, so the tree nginx serves
# is a photograph of the repository taken at build time. That is what a release
# artifact is and it is not the problem. The problem was what got SAID about it:
# `apps.sh` fetched /APK:OS/ and reported `running · HTTP 200`, and that row is
# equally true of a shell built at any point in the past — so "why can I not see
# my change" was a question the card had room to answer and did not. Same shape
# as the container that said `Up 4 minutes (healthy)` over seven agents whose
# states it had never asked about: the address answers, and the thing at the
# address is not the thing you are looking at.
#
# BUILD TIME, NOT A COMMIT. A git SHA would have to arrive as a build ARG, which
# is "unknown" on every build where nobody exported it — a stamp that lies by
# omission is worse than no stamp. The clock is always available and always
# true, and it answers the question that was actually asked: if the build
# predates your edit, that is the whole explanation.
#
# LAYER CACHING IS THE FEATURE HERE, not a bug to work around. This RUN sits
# below every COPY, so it re-executes exactly when the content above it changed
# and is reused when it did not — which means a cached stamp is reporting a
# genuinely unchanged image. PLAN-306.01.
RUN date -u '+%Y-%m-%d %H:%M:%SZ' > /usr/share/nginx/html/.build-stamp

# THE SAME STAMP, MACHINE-READABLE, plus the tree set as it was at build time.
#
# TWO FILES AND NOT ONE, because they have two readers with two constraints.
# `.build-stamp` is read by `docker exec cat` from the manager's apps.sh and is
# a bare line on purpose. `status.json` is fetched by a BROWSER from
# /status.html, which cannot exec into anything and cannot list a directory --
# so the tree set has to be written down here, at the only moment something with
# a shell can see it.
#
# THE TREE RULE IS THE ONE apps.sh ALREADY USES, and it has to stay identical or
# the status page and the manager disagree about what this image serves: skip
# symlinks (`FrontEnd`, `engine`, `BareMetal`, `Documentation` are aliases, and
# listing both says one thing twice), take directories only, `APK:OS` first
# because it is the desktop the other three trees are opened BY.
#
# ISO-8601 WITH A Z, not the human stamp above: the page subtracts it from the
# clock to say how old the image is, and `2026-09-05 00:33:05Z` does not parse
# in a browser. Both are written from one `date` call so they cannot disagree.
#
# EVERY TEST IS AN `if`, and none of them is `[ … ] && continue`. Under `set -e`
# a two-part list whose first half is false RETURNS false, so the shell exits --
# on the first tree that is not a symlink, which is every one of them. The
# build then fails at the last layer with no output, which is the failure this
# whole file is least able to explain.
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

# Expose HTTP port 80
EXPOSE 80

CMD ["nginx", "-g", "daemon off;"]
