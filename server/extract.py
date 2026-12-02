"""Text extraction for documents that are not images.

The functions here are pure: they take bytes and give text back. The OCR
engine is not involved; a PDF without a text layer is turned into page
images by the caller and sent through the engine.
"""
import io

TEXT_MIMES = ('text/plain', 'text/markdown', 'text/csv', 'text/html')
DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
PDF_MIME = 'application/pdf'

# A PDF with fewer characters than this on all pages is treated as a scan.
PDF_TEXT_MIN_CHARS = 20


class ExtractError(Exception):
    """The file cannot be read at all (maps to 422)."""


class UnsupportedType(Exception):
    """The mime type is not handled by the extractor (maps to 415)."""


def is_text_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() in TEXT_MIMES


def is_docx_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() == DOCX_MIME


def is_pdf_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() == PDF_MIME


def decode_text(data):
    """Decode text bytes, trying UTF-8 first and Big5 second."""
    for encoding in ('utf-8', 'big5'):
        try:
            return data.decode(encoding)
        except UnicodeDecodeError:
            continue
    return data.decode('utf-8', errors='replace')


def pdf_pages_text(data):
    """The text of every page of a PDF, as a list of strings."""
    try:
        import pypdfium2 as pdfium
    except ImportError as error:  # pragma: no cover - the dependency is pinned
        raise ExtractError('pypdfium2 is not installed') from error
    try:
        document = pdfium.PdfDocument(io.BytesIO(data))
    except Exception as error:
        raise ExtractError('not a readable PDF') from error
    pages = []
    try:
        for page in document:
            text_page = page.get_textpage()
            try:
                # get_text_bounded() is the whole page; get_text_range() is the
                # old name for it and warns about the redirect in 4.30.
                read = getattr(text_page, 'get_text_bounded', None)
                pages.append(read() if read else text_page.get_text_range())
            finally:
                text_page.close()
            page.close()
    finally:
        document.close()
    return pages


def pdf_is_scanned(pages, minimum=PDF_TEXT_MIN_CHARS):
    """True when the pages hold too little text to be a text PDF."""
    total = sum(len((page or '').strip()) for page in pages)
    return total < minimum


def docx_text(data):
    """The paragraphs of a .docx file."""
    try:
        import docx  # python-docx
    except ImportError as error:  # pragma: no cover - the dependency is pinned
        raise ExtractError('python-docx is not installed') from error
    try:
        document = docx.Document(io.BytesIO(data))
    except Exception as error:
        raise ExtractError('not a readable docx file') from error
    return '\n'.join(paragraph.text for paragraph in document.paragraphs)
