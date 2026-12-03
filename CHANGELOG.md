# Changelog

## Unreleased

This section lists the changes of this fork. The entries below it describe the
upstream releases of `ocr_search` and keep their original command names.
See [docs/FORK-NOTES.md](docs/FORK-NOTES.md) for the full comparison.

### Renamed

- The app id was renamed from `ocr_search` to `docindex`. The PHP namespace
  stays `OCA\OcrSearch`, so the classes did not change.
- The commands are now `occ docindex:index`, `docindex:process`,
  `docindex:status`, `docindex:retry-failed` and `docindex:clear`.
- The index table is now `docindex_index`.
- The settings section, the sidebar tab and the built bundle are named
  `docindex` (`js/docindex.js`).

### Added

- Documents are extracted, not only images. The OCR service gained
  `POST /v1/extract`, which reads the text layer out of PDF, docx, xlsx, pptx,
  odt, ods, odp, txt, md, csv and html files, and renders the pages of a PDF
  without a usable text layer to images and recognises them one by one. The app
  decides per mime type which path a file takes, so a PDF with a text layer costs
  no recognition at all. Legacy binary Office formats (`.doc`, `.xls`, `.ppt`)
  are not handled and are not indexed.
- The index scope can be limited to certain storages. The new `mounts` setting
  lists the host paths that may be indexed; a file outside the list is stored
  as skipped with the reason instead of being indexed. An empty list keeps the
  upstream behaviour and allows every storage the user can reach.
- A background job reconciles the allowed storages every ten minutes and
  queues what it finds. Files that arrive outside Nextcloud — copied onto the
  host, written through NFS or SMB — produce no file event and were never
  indexed before.
- The time the app waits for the OCR service is configurable (`ocr_timeout`,
  default 600 seconds, accepted range 30…3600). It was fixed at 180 seconds,
  which was too short for a large PDF: the service finished the extraction,
  but the app had already given up on it.
- Two images are published for every change: `docindex-app`, which an init
  container unpacks into the Nextcloud installation, and `docindex-sidecar`,
  the OCR service.
- Documentation for the fork: `docs/FORK-NOTES.md`,
  `docs/DEPLOY-KUBERNETES.md` and `docs/部署與改動說明.md`.

### Fixed

- The queue lease is now longer than the OCR call. A claimed row used to be
  hidden from other workers for a fixed 600 seconds while the timeout could
  reach 3600 seconds; when the lease expired during the call, a second worker
  picked up the same file and the result of the first one was discarded
  without an error. The lease is now the timeout plus a minute.
- The background job reconciles with the live priority. It queued the files it
  found with the backlog priority, while the background job only ever picks up
  live rows, so files added on the host were indexed by a manual
  `occ docindex:index` and `occ docindex:process` only.

## 1.0.1

- OCR service: memory no longer grows over a long indexing run; the model is
  reloaded when the process passes `OCR_MAX_RSS_MIB` (default 600).
- OCR service: large JPEG scans are decoded at reduced size instead of being
  refused; the pixel limit applies to what is held in memory (default 40 MP).
- An image that is beyond the limits of the service is skipped at once
  instead of being retried five times.
- An image that makes the service stop no longer blocks the rest of the queue.

## 1.0.0

- First release in the Nextcloud App Store.
- The OCR service token is stored as a sensitive value.
- `occ ocr_search:clear --yes` deletes the index.
- The OCR service image is published on GHCR.
- Tested on Nextcloud 33 to 35 and on SQLite, MariaDB and PostgreSQL.

## 0.1.1

- Search ignores whitespace and punctuation, so a phrase copied from the
  recognised text matches even where a line ended after a comma, a full stop
  or a digit. Existing index entries are updated on upgrade; nothing has to be
  recognised again.

## 0.1.0

- Unified search provider for the text recognised in images.
- Automatic indexing of new and changed images through the background job.
- `occ ocr_search:index`, `ocr_search:process`, `ocr_search:status` and
  `ocr_search:retry-failed` for bulk indexing.
- Sidebar tab with the recognised text and a copy button.
- OCR service (`server/`) based on PP-OCRv5 mobile and ONNX Runtime.
