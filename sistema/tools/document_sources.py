"""Localiza evidencia sin OCR ni peticiones externas; nunca inventa páginas."""
import json
import sys
import zipfile
from pathlib import Path


def sections(path, name):
    ext = Path(name).suffix.lower()
    result = []

    def add(label, text, page=None):
        if len(result) < 200:
            result.append(dict(id=f's{len(result)+1}', label=label, text=text[:12000], page=page))

    if ext in ('.docx', '.xlsx'):
        with zipfile.ZipFile(path) as z:
            if sum(i.file_size for i in z.infolist()) > 100 * 1024 * 1024:
                raise ValueError('Archivo descomprimido demasiado grande.')
    if ext == '.pdf':
        import pypdfium2 as pdfium
        pdf = pdfium.PdfDocument(path)
        try:
            for i in range(min(len(pdf), 40)):
                page = pdf[i]
                tp = page.get_textpage()
                try:
                    text = tp.get_text_range().strip()
                    add(f'Página {i+1}' + ('' if text else ' · contenido visual'), text or '[Esta página contiene contenido visual. Utiliza la imagen original adjunta; no se encontró texto extraíble.]', i+1)
                finally:
                    tp.close()
                    page.close()
        finally:
            pdf.close()
    elif ext == '.xlsx':
        import openpyxl
        wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
        try:
            for sheet in wb.worksheets:
                if sheet.sheet_state != 'visible':
                    continue
                if (sheet.max_row or 0) > 10000 or (sheet.max_column or 0) > 200:
                    raise ValueError('Hoja demasiado grande.')
                lines, first, last = [], None, None
                for row in sheet.iter_rows():
                    cells = [f'{c.coordinate}: {c.value}' for c in row if c.value is not None]
                    if not cells:
                        continue
                    first = first or row[0].row
                    last = row[0].row
                    lines.append(' | '.join(cells))
                    if len(lines) >= 12:
                        add(f'Hoja «{sheet.title}» · filas {first}–{last}', '\n'.join(lines))
                        lines, first = [], None
                if lines:
                    add(f'Hoja «{sheet.title}» · filas {first}–{last}', '\n'.join(lines))
                elif first is None and last is None:
                    add(f'Hoja «{sheet.title}»', '[Sin celdas con valores extraíbles; puede contener imágenes o diagramas.]')
        finally:
            wb.close()
    elif ext == '.docx':
        from docx import Document
        doc = Document(path)
        ns = '{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
        lines, start, end = [], None, None
        for number, paragraph in enumerate(doc.element.body.iter(ns+'p'), 1):
            text = ''.join(t.text or '' for t in paragraph.iter(ns+'t')).strip()
            if not text:
                continue
            start = start or number
            end = number
            lines.append(text)
            if len(lines) >= 10:
                add(f'Párrafos {start}–{end} del cuerpo del Word', '\n'.join(lines))
                lines, start = [], None
        if lines:
            add(f'Párrafos {start}–{end} del cuerpo del Word', '\n'.join(lines))
        if not result:
            add('Word · contenido visual', '[Sin texto extraíble. Consulta las imágenes originales; no se conoce la paginación de este Word.]')
    elif ext in ('.jpg', '.jpeg', '.png', '.webp'):
        add('Fotografía original', '[Utiliza únicamente el contenido visible de la fotografía original adjunta.]')
    elif ext in ('.txt', '.csv'):
        lines = Path(path).read_text(encoding='utf-8-sig', errors='replace').splitlines()
        for start in range(0, min(len(lines), 2000), 30):
            add(f'Líneas {start+1}–{min(start+30, len(lines))}', '\n'.join(lines[start:start+30]))
    return result


if __name__ == '__main__':
    try:
        request = json.load(sys.stdin)
        print(json.dumps(dict(sections=sections(request['path'], request['name'])), ensure_ascii=True))
    except Exception:
        print(json.dumps(dict(sections=[])))
