# Changelog

## Unreleased

- The time the app waits for the OCR service is configurable (`ocr_timeout`,
  default 600 seconds). It was fixed at 180 seconds, which was too short for
  a large PDF: the service finished the extraction, but the app had already
  given up on it.
- The app id was renamed from `ocr_search` to `docindex`. The PHP namespace
  stays `OCA\OcrSearch`, so the classes did not change.
- The commands are now `occ docindex:index`, `docindex:process`,
  `docindex:status`, `docindex:retry-failed` and `docindex:clear`.
- The index table is now `docindex_index`.
- The settings section, the sidebar tab and the built bundle are named
  `docindex` (`js/docindex.js`).
- The entries below describe the upstream releases of `ocr_search` and keep
  their original command names.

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
