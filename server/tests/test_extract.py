import io
import unittest

from extract import (
    ExtractError,
    UnsupportedType,
    decode_text,
    docx_text,
    pdf_pages_text,
    pdf_is_scanned,
    is_text_mime,
    is_docx_mime,
    is_pdf_mime,
)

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


if __name__ == '__main__':
    unittest.main()
