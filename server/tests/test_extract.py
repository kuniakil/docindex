import io
import unittest

import _paths  # noqa: F401  (puts server/ on the import path)
from extract import (
    ExtractError,
    decode_text,
    docx_text,
    is_docx_mime,
    is_pdf_mime,
    is_text_mime,
    pdf_is_scanned,
    pdf_pages_text,
)
from fixtures import BLANK_PDF, TEXT_PDF

TEXT = 'Hello 世界 繁體中文'


class TextMimeTest(unittest.TestCase):
    def test_text_mimes(self):
        self.assertTrue(is_text_mime('text/plain'))
        self.assertTrue(is_text_mime('text/markdown'))
        self.assertTrue(is_text_mime('text/csv'))
        self.assertFalse(is_text_mime('application/pdf'))

    def test_docx_mime(self):
        self.assertTrue(is_docx_mime(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))
        self.assertFalse(is_docx_mime('application/pdf'))

    def test_pdf_mime(self):
        self.assertTrue(is_pdf_mime('application/pdf'))
        self.assertFalse(is_pdf_mime('image/png'))


class DecodeTextTest(unittest.TestCase):
    def test_utf8(self):
        self.assertEqual(decode_text(TEXT.encode('utf-8')), TEXT)

    def test_big5(self):
        self.assertEqual(decode_text('繁體中文'.encode('big5')), '繁體中文')

    def test_replaces_undecodable_bytes(self):
        self.assertIsInstance(decode_text(b'abc\xff\xfedef'), str)


class PdfTextTest(unittest.TestCase):
    def test_pdf_pages_text_of_empty_bytes_raises(self):
        with self.assertRaises(ExtractError):
            pdf_pages_text(b'not a pdf')

    def test_pdf_is_scanned_is_false_for_text_layer(self):
        # A real PDF with a text layer is produced by the test helper below.
        self.assertFalse(pdf_is_scanned(['這是一份有足夠文字層內容的 PDF 第一頁', '以及第二頁的更多文字內容']))


class DocxTextTest(unittest.TestCase):
    def test_docx_text_of_empty_bytes_raises(self):
        with self.assertRaises(ExtractError):
            docx_text(b'not a docx')


try:
    import pypdfium2  # noqa: F401
    HAVE_PDFIUM = True
except ImportError:
    HAVE_PDFIUM = False

try:
    import docx  # noqa: F401
    HAVE_DOCX = True
except ImportError:
    HAVE_DOCX = False


@unittest.skipUnless(HAVE_PDFIUM, 'pypdfium2 is not installed')
class RealPdfTest(unittest.TestCase):
    """A PDF that really carries a text layer."""

    def test_text_layer_is_read(self):
        pages = pdf_pages_text(TEXT_PDF)
        self.assertEqual(len(pages), 1)
        self.assertIn('Hello PDF text layer world', pages[0])

    def test_text_layer_pdf_is_not_scanned(self):
        self.assertFalse(pdf_is_scanned(pdf_pages_text(TEXT_PDF)))

    def test_pdf_without_text_is_scanned(self):
        pages = pdf_pages_text(BLANK_PDF)
        self.assertEqual(len(pages), 1)
        self.assertTrue(pdf_is_scanned(pages))


@unittest.skipUnless(HAVE_DOCX, 'python-docx is not installed')
class RealDocxTest(unittest.TestCase):
    def test_paragraphs_are_read(self):
        import docx
        buffer = io.BytesIO()
        document = docx.Document()
        document.add_paragraph('Hello docx 世界')
        document.add_paragraph('第二段')
        document.save(buffer)
        text = docx_text(buffer.getvalue())
        self.assertIn('Hello docx 世界', text)
        self.assertIn('第二段', text)


if __name__ == '__main__':
    unittest.main()
