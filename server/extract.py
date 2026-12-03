"""Text extraction for documents that are not images.

The functions here are pure: they take bytes and give text back. The OCR
engine is not involved; a PDF without a text layer is turned into page
images by the caller and sent through the engine.
"""
import io

TEXT_MIMES = ('text/plain', 'text/markdown', 'text/csv', 'text/html')
DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
PPTX_MIME = 'application/vnd.openxmlformats-officedocument.presentationml.presentation'
ODF_MIMES = (
    'application/vnd.oasis.opendocument.text',
    'application/vnd.oasis.opendocument.spreadsheet',
    'application/vnd.oasis.opendocument.presentation',
)
PDF_MIME = 'application/pdf'

# A PDF with fewer characters than this on all pages is treated as a scan.
PDF_TEXT_MIN_CHARS = 20
# Upper bound for uncompressed ODF content.xml (50 MiB) to guard against zip bombs.
ODF_MAX_XML_BYTES = 50 * 1024 * 1024


class ExtractError(Exception):
    """The file cannot be read at all (maps to 422)."""


class UnsupportedType(Exception):
    """The mime type is not handled by the extractor (maps to 415)."""


def is_text_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() in TEXT_MIMES


def is_docx_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() == DOCX_MIME


def is_xlsx_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() == XLSX_MIME


def is_pptx_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() == PPTX_MIME


def is_odf_mime(content_type):
    return (content_type or '').split(';')[0].strip().lower() in ODF_MIMES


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


def xlsx_text(data):
    """Sheet names and non-empty cell values of an .xlsx workbook."""
    try:
        import openpyxl
    except ImportError as error:  # pragma: no cover - the dependency is pinned
        raise ExtractError('openpyxl is not installed') from error
    try:
        workbook = openpyxl.load_workbook(io.BytesIO(data), read_only=True, data_only=True)
    except Exception as error:
        raise ExtractError('not a readable xlsx file') from error
    parts = []
    try:
        for sheet in workbook.worksheets:
            parts.append(sheet.title)
            for row in sheet.iter_rows(values_only=True):
                cells = [str(cell) for cell in row if cell is not None and str(cell) != '']
                if cells:
                    parts.append('\t'.join(cells))
    except Exception as error:
        raise ExtractError('not a readable xlsx file') from error
    finally:
        workbook.close()
    return '\n'.join(parts)


def _iter_pptx_shape_text(shape):
    if getattr(shape, 'has_text_frame', False) and shape.text_frame is not None:
        text = shape.text_frame.text.strip()
        if text:
            yield text
    if getattr(shape, 'has_table', False) and shape.table is not None:
        for row in shape.table.rows:
            cells = [cell.text.strip() for cell in row.cells if cell.text and cell.text.strip()]
            if cells:
                yield '\t'.join(cells)
    if hasattr(shape, 'shapes'):
        for subshape in shape.shapes:
            yield from _iter_pptx_shape_text(subshape)


def pptx_text(data):
    """Text frames, tables, group shapes, and speaker notes of a .pptx presentation."""
    try:
        from pptx import Presentation
    except ImportError as error:  # pragma: no cover - the dependency is pinned
        raise ExtractError('python-pptx is not installed') from error
    try:
        presentation = Presentation(io.BytesIO(data))
    except Exception as error:
        raise ExtractError('not a readable pptx file') from error
    parts = []
    try:
        for slide in presentation.slides:
            for shape in slide.shapes:
                parts.extend(_iter_pptx_shape_text(shape))
            if slide.has_notes_slide and slide.notes_slide.notes_text_frame is not None:
                notes = slide.notes_slide.notes_text_frame.text.strip()
                if notes:
                    parts.append(notes)
    except Exception as error:
        raise ExtractError('not a readable pptx file') from error
    return '\n'.join(parts)


def odf_text(data, max_xml_bytes=ODF_MAX_XML_BYTES):
    """Plain text extracted from content.xml of an .odt/.ods/.odp archive."""
    import xml.etree.ElementTree as ET
    import zipfile

    try:
        with zipfile.ZipFile(io.BytesIO(data)) as archive:
            info = archive.getinfo('content.xml')
            if info.file_size > max_xml_bytes:
                raise ExtractError('ODF content.xml exceeds size limit')
            with archive.open(info) as stream:
                xml_bytes = stream.read(max_xml_bytes + 1)
                if len(xml_bytes) > max_xml_bytes:
                    raise ExtractError('ODF content.xml exceeds size limit')
    except ExtractError:
        raise
    except Exception as error:
        raise ExtractError('not a readable ODF file') from error

    try:
        root = ET.fromstring(xml_bytes)
    except Exception as error:
        raise ExtractError('not a readable ODF XML') from error

    lines = []
    for elem in root.iter():
        tag = elem.tag.split('}')[-1] if '}' in elem.tag else elem.tag
        if tag in ('p', 'h'):
            text = ''.join(elem.itertext()).strip()
            if text:
                lines.append(text)
    return '\n'.join(lines)
