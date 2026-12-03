# Fork notes — what this repository changes compared to upstream

This repository is a fork of [`rurutheGeek/nextcloud-ocr-search`](https://github.com/rurutheGeek/nextcloud-ocr-search)
(the upstream app *ocr_search*, by rurutheGeek). The upstream README describes the
app as it was released; this file describes what the fork adds, why, and how the
two can be kept in sync.

The fork keeps the upstream architecture: a Nextcloud app that queues file ids,
a background job that reads the files and calls an OCR service over HTTP, and a
normalised text column that the unified search provider queries with `LIKE`.

- [What changed](#what-changed)
- [Why](#why)
- [Deployment](#deployment)
- [Settings reference](#settings-reference)
- [Bugs this fork fixes](#bugs-this-fork-fixes)
- [Syncing with upstream](#syncing-with-upstream)

---

## What changed

### 1. The app is called `docindex`

The upstream app id `ocr_search` was renamed to `docindex`, because the fork also
indexes **documents**, not only images, and the name should say so.

| Where | Upstream | This fork |
| --- | --- | --- |
| App id | `ocr_search` | `docindex` |
| Settings keys | `ocr_search.*` | `docindex.*` |
| Search provider id | `ocr_search` | `docindex` |
| Index table | `ocr_search_index` | `docindex_index` |
| Commands | `occ ocr_search:index` … | `occ docindex:index` … |
| Front-end bundle | `js/ocr_search.js` | `js/docindex.js` |

The PHP namespace stays `OCA\OcrSearch` on purpose: renaming it would invalidate
every serialised class name and every stored reference on an upgrade.

### 2. Documents are extracted, not only images

The upstream service only recognises images. The fork adds `POST /v1/extract`,
which dispatches on the mime type:

| Kind | Formats | How |
| --- | --- | --- |
| Text layer | PDF, docx, txt, md, csv, html | read the text out of the file |
| Scanned | PDF without a usable text layer | render every page to an image (`scale=2`) and OCR the page images |
| Image | JPEG, PNG, WebP, GIF, BMP, TIFF, HEIC/HEIF | `POST /v1/ocr`, unchanged |

The spreadsheet and presentation formats (xlsx, pptx, odf) are **not** handled
by the extractor: they are neither read nor recognised. A file of such a type
is not indexed. The list of types that are queued comes from the `mime_types`
setting, whose default is the set above.

The app decides which path a file takes from its mime type, so a text PDF costs
no OCR at all.

### 3. The index scope can be limited to certain storages

The new `mounts` setting lists the host paths that may be indexed, for example
`/mnt/external,/mnt/documents`. A file that lives outside the list is not
indexed; it is stored in the queue as *skipped* with the reason, so an
administrator can see why a file was not indexed instead of wondering where it
went.

Without the setting every storage the user can reach is allowed, which is the
upstream behaviour.

### 4. A background job actively reconciles the allowed storages

Nextcloud learns about a new file from its own file events. A file that is
copied onto the host behind Nextcloud's back — `cp` on the server, an NFS or
SMB write, a sync client that writes directly — does not produce such an event.

The new `Reconcile` background job runs every ten minutes, scans the allowed
storages and queues what it finds. Together with the whitelist this makes
"every file that is allowed to be indexed ends up in the index" true, no matter
how the file arrived.

### 5. The time the app waits for the OCR service is configurable

The upstream app waited a fixed 180 seconds for the service. A large scanned
PDF is rendered and recognised page by page and easily needs more than that,
so the service finished the work while the app had already given up on it.

The new `ocr_timeout` setting (default 600 seconds, accepted range 30…3600)
is used for both `/v1/ocr` and `/v1/extract` and can be changed from the
admin page or with `occ config:app:set docindex ocr_timeout --value=…`
without rebuilding anything.

### 6. Two images are published for every change

The fork builds and pushes two images to GHCR:

| Image | Purpose |
| --- | --- |
| `ghcr.io/kuniakil/docindex-app` | the app files, unpacked into `custom_apps/docindex` by an init container |
| `ghcr.io/kuniakil/docindex-sidecar` | the OCR service |

The app image exists so that the Nextcloud image itself can stay the official
one — the app is added to the running instance by an init container instead of
by forking `nextcloud/docker`. See [Deployment](DEPLOY-KUBERNETES.md).

---

## Why

The fork was built for a single Nextcloud instance on a small Kubernetes
cluster (4 vCPU, 30 GiB) that stores scanned documents and manuals in an
object-storage mount. Three constraints shaped everything:

1. **No heavyweight search engine.** The N100 has no room for Elasticsearch, so
   the index stays a plain column in the existing MariaDB and the search stays
   a `LIKE` over the normalised text.
2. **Files arrive from outside Nextcloud.** Most documents are copied onto the
   server by hand or by a sync job, not uploaded through the web interface.
   That is what the whitelist and the reconcile job exist for.
3. **The cluster is production.** Every behaviour was verified against a real
   instance rather than a container on a laptop, and the OCR service is kept
   small enough to sit next to Nextcloud on the same host.

The changes are kept close to upstream on purpose: the PHP namespace, the class
layout, the HTTP contract of the OCR service and the shape of the index table
are unchanged wherever the fork did not need to touch them. That keeps
updating from upstream cheap.

---

## Deployment

The app and the service are two separate deployments:

- The **app** goes into the Nextcloud container. In a Helm setup this is an
  init container that unpacks the app image into `custom_apps/docindex` on the
  persistent volume, so the Nextcloud image itself stays official.
- The **service** is an ordinary container next to Nextcloud, reached over the
  cluster network. It needs a shared token and nothing else.

The complete guide, including the Kubernetes manifests, the whitelist
configuration and the pitfalls we hit, is in
**[docs/DEPLOY-KUBERNETES.md](DEPLOY-KUBERNETES.md)**.

Two rules are worth repeating here, because both fail silently:

- **Every app release needs a new image tag.** With `imagePullPolicy: IfNotPresent`
  the node keeps the image it already has, even when the same tag was rebuilt.
  A deployment that "succeeded" may still be running the old code.
- **Bump `<version>` in `appinfo/info.xml` whenever the app changes.** The
  migration and the repair steps run from `AppManager::upgradeApp()`, which
  fires when the version in the file differs from the installed version.

---

## Settings reference

| Key | Default | Meaning |
| --- | --- | --- |
| `ocr_url` | – | base URL of the OCR service |
| `ocr_token` | – | shared bearer token (stored sensitive) |
| `max_side` | `1024` | longest side in pixels the service recognises on |
| `mime_types` | JPEG, PNG, WebP, GIF, BMP, TIFF, HEIC/HEIF, PDF, plain text, Markdown, CSV, docx | comma separated list of the types that are queued |
| `min_size` | `0` | smaller files are skipped |
| `image_min_size` | `4096` | smaller images are skipped (icons) |
| `max_size` | `31457280` | larger files are skipped |
| `mounts` | – | comma separated list of the host paths that may be indexed; empty means every storage |
| `ocr_timeout` | `600` | seconds the app waits for the OCR service (30…3600) |

The last two are additions of this fork.

---

## Bugs this fork fixes

These were found while running the app on a real instance. All three failed
silently — nothing was logged as an error, the work simply did not happen.

1. **The OCR timeout was too short for large documents.** The service answered
   with `200 OK` after 290 seconds, the app had given up after 180. Fixed by
   the `ocr_timeout` setting (5).
2. **The queue lease was shorter than the timeout.** A claimed row was hidden
   from other workers for a fixed 600 seconds, but the timeout can be up to
   3600. When the lease expired while the OCR call was still running, a second
   worker picked up the same file and the result of the first one was
   discarded — without an error. The lease is now `ocr_timeout + 60`.
3. **Files added on the host were never indexed automatically.** The reconcile
   job queued them with the *backlog* priority, while the background job only
   ever picks up *live* rows. The two never met, so only a manual
   `occ docindex:index` + `occ docindex:process` ever indexed such a file.
   The reconcile job now queues with the live priority.

---

## Syncing with upstream

```bash
git remote -v
# origin   https://github.com/kuniakil/docindex.git
# upstream https://github.com/rurutheGeek/nextcloud-ocr-search.git

git fetch upstream
git log --oneline upstream/main..HEAD     # what the fork has
git log --oneline HEAD..upstream/main     # what upstream has
git merge upstream/main                   # or rebase, whichever the team prefers
```

Before merging, check the three places where the fork deliberately diverges
from upstream and would conflict:

| File | Divergence |
| --- | --- |
| `appinfo/info.xml` | app id, app version, `<nextcloud max-version>`, the added background job and the renamed commands |
| `lib/Service/Indexer.php` | the document/image split and the `priority` argument of `enqueueFolder()` |
| `lib/Service/Settings.php` | the added settings (`mounts`, `ocr_timeout`) |

The upstream project is licensed AGPL-3.0-or-later, and so is this fork.
