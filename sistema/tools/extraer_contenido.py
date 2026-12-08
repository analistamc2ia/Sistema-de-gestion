"""Extrae texto e imágenes locales para el lector de documentos de n8n."""
import base64
import io
import json
import sys
import zipfile
from datetime import date, datetime
from pathlib import Path
from PIL import Image, ImageOps
from lector_presupuesto import reader_profile

MAX_TEXT = 16000


def value_text(value):
    if value is None:
        return ''
    if isinstance(value, datetime):
        return value.date().isoformat() if value.time().isoformat() == '00:00:00' else value.isoformat(sep=' ')
    if isinstance(value, date):
        return value.isoformat()
    return str(value).strip()


def image_candidate(raw, source, order):
    try:
        with Image.open(io.BytesIO(raw)) as original:
            area = original.width * original.height
            if area > 25000000:
                return None
            original.load()
            if original.format in ('PNG', 'JPEG', 'WEBP') and len(raw) <= 900000 and max(original.size) <= 2200:
                mime = {'PNG':'image/png', 'JPEG':'image/jpeg', 'WEBP':'image/webp'}[original.format]
            else:
                picture = ImageOps.exif_transpose(original).convert('RGB')
                picture.thumbnail((2200, 2200))
                output = io.BytesIO()
                picture.save(output, format='JPEG', quality=86, optimize=True)
                raw, mime = output.getvalue(), 'image/jpeg'
                if len(raw) > 1000000:
                    return None
            return {'area':area, 'order':order, 'source':source, 'url':'data:' + mime + ';base64,' + base64.b64encode(raw).decode('ascii')}
    except Exception:
        return None


def extract(path, filename):
    extension = Path(filename).suffix.lower()
    if Path(path).stat().st_size > 20 * 1024 * 1024:
        raise ValueError('El archivo supera 20 MB.')
    text, candidates, warnings = [], [], []
    total_visual, unreadable = 0, 0
    if extension in ('.xlsx', '.docx'):
        with zipfile.ZipFile(path) as archive:
            if sum(p.file_size for p in archive.infolist()) > 100 * 1024 * 1024:
                raise ValueError('El archivo descomprimido supera 100 MB. Divide el documento.')
            prefix = 'xl/media/' if extension == '.xlsx' else 'word/media/'
            parts = [p for p in archive.infolist() if p.filename.startswith(prefix) and not p.is_dir()]
            total_visual = len(parts)
            for order, part in enumerate(parts):
                candidate = image_candidate(archive.read(part), f'Imagen incrustada {order+1}', order) if part.file_size <= 15 * 1024 * 1024 else None
                if candidate:
                    candidates.append(candidate)
                else:
                    unreadable += 1
        if extension == '.xlsx':
            import openpyxl
            with open(path, 'rb') as stream:
                workbook = openpyxl.load_workbook(stream, read_only=True, data_only=True)
                try:
                    for sheet in workbook.worksheets:
                        if sheet.sheet_state != 'visible':
                            warnings.append(f'Hoja oculta no analizada: {sheet.title}.')
                            continue
                        if (sheet.max_row or 0) > 10000 or (sheet.max_column or 0) > 200:
                            raise ValueError(f'La hoja {sheet.title} supera 10,000 filas o 200 columnas. Divide el archivo.')
                        text.append('Hoja: ' + sheet.title)
                        for row in sheet.iter_rows():
                            values = []
                            for cell in row:
                                value = value_text(cell.value)
                                if isinstance(cell.value, (int, float)) and '%' in (cell.number_format or ''):
                                    value = f'{cell.value*100:.8g}%'
                                if value:
                                    values.append(f'{cell.coordinate}: {value}')
                            if values:
                                text.append(' | '.join(values))
                finally:
                    workbook.close()
        else:
            from docx import Document
            document = Document(path)
            # Incluye párrafos y tablas en el orden del cuerpo del Word.
            namespace = '{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
            for paragraph in document.element.body.iter(namespace + 'p'):
                line = ''.join(t.text or '' for t in paragraph.iter(namespace + 't')).strip()
                if line:
                    text.append(line)
    elif extension == '.pdf':
        import pdfplumber
        import pypdfium2 as pdfium
        eligible = []
        with pdfplumber.open(path) as pdf:
            if len(pdf.pages) > 40:
                raise ValueError('El PDF supera 40 páginas. Divide el documento.')
            for index, page in enumerate(pdf.pages):
                line = page.extract_text() or ''
                if line.strip():
                    text.append(f'[Página {index+1}]\n{line}')
                page_area = page.width * page.height or 1
                large_picture = any(abs(p.get('width',0) * p.get('height',0)) >= page_area * .10 for p in page.images)
                visual = large_picture or len(page.curves) >= 5 or (len(page.lines) >= 15 and len(line) < 1500)
                if visual:
                    eligible.append(index)
        total_visual = len(eligible)
        if eligible:
            pdf = pdfium.PdfDocument(path)
            try:
                for index in eligible[:3]:
                    page = pdf[index]
                    bitmap = page.render(scale=min(1.8, 1800/max(page.get_size())))
                    try:
                        picture = bitmap.to_pil()
                        output = io.BytesIO()
                        picture.save(output, format='PNG')
                        candidate = image_candidate(output.getvalue(), f'Página {index+1} del PDF', index)
                        if candidate:
                            candidates.append(candidate)
                        else:
                            unreadable += 1
                    finally:
                        bitmap.close()
                        page.close()
            finally:
                pdf.close()
    else:
        raise ValueError('El extractor acepta PDF, DOCX o XLSX.')
    full_text = '\n'.join(text).strip()
    if len(full_text) > MAX_TEXT:
        raise ValueError('El documento supera 16,000 caracteres extraídos. Divídelo; no se resumirá texto recortado.')
    # Prioriza diagramas grandes frente a logotipos y conserva su orden original.
    ranked = sorted(candidates, key=lambda c:c['area'], reverse=True)
    if ranked:
        selected = [c for c in ranked if c['area'] >= ranked[0]['area'] * .10][:3]
        selected.sort(key=lambda c:c['order'])
    else:
        selected = []
    if total_visual > len(selected):
        warnings.append(f'Lectura visual parcial: {len(selected)} de {total_visual} imágenes o páginas visuales incluidas; se priorizan las principales y se omiten las restantes.')
    if unreadable:
        warnings.append(f'{unreadable} imágenes no pudieron leerse en un formato compatible.')
    if not full_text and not selected:
        raise ValueError('No se encontró texto ni contenido visual legible en el archivo.')
    return {'ok':True,'texto':full_text,**reader_profile(full_text,[{'url':c['url'],'fuente':c['source']} for c in selected]), 'advertencias':warnings, 'cobertura_visual':{'detectadas':total_visual,'incluidas':len(selected)}}


if __name__ == '__main__':
    try:
        request = json.load(sys.stdin)
        print(json.dumps(extract(request['path'], request['filename']), ensure_ascii=True))
    except Exception as error:
        print(json.dumps({'ok':False,'error':str(error) if isinstance(error, ValueError) else 'No se pudo leer el contenido del documento. Comprueba su formato y que no esté cifrado.'},ensure_ascii=True))
        sys.exit(1)
