# docindex — OCR and full text search for Nextcloud

Find images by the text inside them — screenshots first of all, and also
photos of notes, signs and documents — from the Nextcloud unified search.
This fork also indexes **documents**: PDFs, Word, Excel, PowerPoint, OpenDocument
and plain text files, including scanned PDFs whose pages are recognised one by
one.

![Search results](screenshots/search.png)

This repository contains two parts that belong together:

| Directory | Part |
| --- | --- |
| repository root | the **docindex** Nextcloud app (PHP + a bundled sidebar tab) |
| [`server/`](server/) | the **OCR service** (Python, PP-OCRv5 mobile on ONNX Runtime, Docker image) |

A short Japanese summary is at the end of this file.

## Documentation

| Document | Content |
| --- | --- |
| [docs/FORK-NOTES.md](docs/FORK-NOTES.md) | what this fork changes compared to upstream, why, and how to sync with upstream again |
| [docs/DEPLOY-KUBERNETES.md](docs/DEPLOY-KUBERNETES.md) | deployment on Kubernetes: the OCR service, the app inside Nextcloud, configuration, verification, releasing a new version, upgrading Nextcloud |
| [docs/部署與改動說明.md](docs/部署與改動說明.md) | the same, in Chinese |
| [server/README.md](server/README.md) | the HTTP contract of the OCR service (`/v1/ocr`, `/v1/extract`) |

## This fork

This repository is a fork of [rurutheGeek/nextcloud-ocr-search](https://github.com/rurutheGeek/nextcloud-ocr-search),
the upstream app *ocr_search*. The upstream README below describes the app as it
was released; this section describes what the fork adds.

| Change | Why |
| --- | --- |
| The app is called `docindex` (`occ docindex:*`, table `docindex_index`) | it indexes documents, not only images |
| Documents are extracted, not only images: `POST /v1/extract` for PDF, docx, xlsx, pptx, odt, ods, odp, txt, md, csv, html; scanned PDFs are rendered page by page and recognised | the upstream service only understands images |
| The index scope can be limited to certain storages (`mounts`) | a shared instance must not index everything it can see |
| A background job reconciles the allowed storages every ten minutes | files that arrive outside Nextcloud — copied onto the host, written by NFS or SMB — produce no file event and would never be indexed |
| The time the app waits for the OCR service is configurable (`ocr_timeout`, default 600 s) | the upstream app waited a fixed 180 s and gave up on large documents |
| Two images are published for every change: `docindex-app` (unpacked by an init container) and `docindex-sidecar` | the Nextcloud image itself can stay the official one |
| Three silent bugs are fixed (short timeout, queue lease, reconcile priority) | see [the fork notes](docs/FORK-NOTES.md) |

**Documentation for this fork** — see [Documentation](#documentation) at the top of this file.

## How it works

```
upload / edit ──▶ docindex queues the file id (one insert, nothing else)
                        │
background job (cron) ──┤ reads the image through Nextcloud
occ docindex:process ─┘        │  POST /v1/ocr  (bearer token, image bytes)
                                 ▼
                           OCR service ──▶ text lines + boxes
                                 │
                 index table in the Nextcloud database
                                 │
unified search ──▶ LIKE on the normalised text ──▶ access check per file
```

- The OCR service is stateless. It never sees the file system or the database.
- Search results are limited to the storages mounted for the searching user
  and every hit is then resolved through that user's own view of the file
  system, so a file that is not shared with you is never returned.
- When the OCR service is down, uploads and viewing are unaffected. Queued
  files wait, and no retry attempt is used up.
- Recognised text is normalised before it is stored and searched: width and
  case, lost voicing marks (ゲ/ケ), old and Chinese forms of kanji (內/内) and
  look-alikes (力/カ) are folded, and whitespace and punctuation are dropped,
  so a phrase copied from the recognised text matches however it was wrapped.

Measured on a 2-CPU, 1 GiB container with six real photos, longest side
1024 px: 0.3–1.1 s per image, 359 MiB peak, about 160 MiB after the model is
unloaded on idle.

## Quick start

### 1. Start the OCR service

```bash
cd server
cp .env.example .env    # set OCR_TOKEN
docker compose up -d    # pulls ghcr.io/ruruthegeek/nextcloud-ocr-search-service; add --build to build it here
curl http://127.0.0.1:8080/healthz
```

The service image of this fork, which includes the document extractor, is
published as `ghcr.io/kuniakil/docindex-sidecar`. The compose file still points
at the upstream image; either build it locally with `--build` or point it at
the fork's image.

See [`server/README.md`](server/README.md) for the HTTP contract and all
settings.

### 2. Install the app

From the [releases page](../../releases) of this repository:

```bash
tar -xzf docindex.tar.gz -C /var/www/html/custom_apps/
occ app:enable docindex
```

On Kubernetes it is easier to let an init container unpack the app image into
the persistent volume; see [docs/DEPLOY-KUBERNETES.md](docs/DEPLOY-KUBERNETES.md).

The upstream app *ocr_search* is published in the
[Nextcloud App Store](https://apps.nextcloud.com/apps/ocr_search); this fork is
not, because it changed the app id and its database table.

### 3. Configure

As an administrator open *Administration settings → OCR Search* and set the
service URL and token, or:

```bash
occ config:app:set docindex ocr_url --value=http://ocr:8080
occ config:app:set docindex ocr_token --value=<same as OCR_TOKEN> --sensitive
```

`--sensitive` matters: without it the token is stored in plain text in
`oc_appconfig`, and `occ config:app:get docindex ocr_token` prints it. The
settings screen of the app always stores it as sensitive.

| Key | Default | Meaning |
| --- | --- | --- |
| `ocr_url` | – | base URL of the OCR service |
| `ocr_token` | – | shared bearer token |
| `max_side` | `1024` | longest side in pixels the service recognises on |
| `mime_types` | JPEG, PNG, WebP, GIF, BMP, TIFF, HEIC/HEIF, PDF, plain text, Markdown, CSV, docx | comma separated list |
| `min_size` | `0` | smaller files are skipped |
| `image_min_size` | `4096` | smaller images are skipped (icons) |
| `max_size` | `31457280` | larger files are skipped |
| `mounts` | – | comma separated list of the host paths that may be indexed; empty means every storage. A file outside the list is stored as *skipped* with the reason |
| `ocr_timeout` | `600` | seconds the app waits for the OCR service (30…3600) |

### 4. Index

New and changed files are queued automatically and read by the
background job (Nextcloud must run background jobs with cron). Images go
through the OCR engine (`POST /v1/ocr`), documents (PDF, plain text,
Markdown, CSV, docx) through the extractor (`POST /v1/extract`).

Existing images:

```bash
occ docindex:index                      # queue everything (or --user alice --path /Photos)
occ docindex:process --max-runtime 3600 # work for at most one hour
occ docindex:status
occ docindex:retry-failed
```

`docindex:index` only queues. The backlog it creates is processed by
`docindex:process` alone, never by the background job, so you choose when
the load happens — for example from a nightly timer. `docindex:process`
exits with status 2 when the OCR service cannot be reached; the queue is left
untouched.

A file is retried up to five times (after 5 min, 20 min, 80 min, 5 h 20 min)
when the service rejects it, then marked as failed.

Files that appear outside Nextcloud — copied onto the host, written through NFS
or SMB — produce no file event. The `Reconcile` background job scans the
storages allowed by the `mounts` setting every ten minutes and queues what it
finds, so such files are indexed automatically as well.

### Searching

Use the magnifier in the top bar (the unified search); results appear under
**Text in images**. In the Files app, press **Search everywhere** next to the
input in the top bar to open it. The search field in the left navigation of
the Files app is a different feature: it only matches file names.

Words separated by spaces must all be present. Whitespace, line breaks and
punctuation are ignored.

### Excluding folders

Put an empty file named `.noocr` into a folder to keep that folder and
everything below it out of the index.

## Copying recognised text

Open the sidebar of an image in the Files app and choose the **Text** tab.

![Recognised text in the sidebar](screenshots/sidebar.png)

## Removing the app

Disabling or removing the app keeps the index, so enabling it again does not
recognise everything a second time. To delete the recognised text first:

```bash
occ docindex:clear --yes
```

## Development

The screenshots are taken by the *Screenshots* workflow from a throwaway
Nextcloud with invented sample pictures (`tools/screenshots/`).

```bash
npm ci && npm run build                 # js/docindex.js and l10n/*.js
docker run --rm -v "$PWD":/app:ro nextcloud:33-apache sh /app/tests/run.sh
python3 -m unittest discover -s server/tests
```

## License

AGPL-3.0-or-later

## 日本語の概要

Nextcloudの統合検索（画面右上の虫めがね）から、画像の中の文字で画像を探せる
ようにするアプリです。主な対象はスクリーンショットです。認識は `server/` のOCRサービス
（PP-OCRv5 mobile／ONNX Runtime、CPUのみ、メモリ1GiB未満）が行います。

- 新規・更新画像はバックグラウンドジョブが自動で索引します。
- 既存画像は `occ docindex:index` でキューに積み、`occ docindex:process
  --max-runtime <秒>` で好きな時間帯に処理します。
- 検索結果に出るのは、検索した利用者がアクセスできるファイルだけです。
- OCRサービスが止まっていても、アップロードと閲覧には影響しません。
- フォルダに `.noocr` を置くと、そのフォルダ以下を索引から外します。
- 認識した文字は、Filesのサイドバーの「文字」タブからコピーできます。
