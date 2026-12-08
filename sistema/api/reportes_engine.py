"""Lectura y cálculo local de reportes. Recibe JSON por stdin; nunca ejecuta archivos."""
import csv
import base64
import io
import json
import math
import re
import sys
import zipfile
from collections import Counter, OrderedDict
from datetime import date, datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from reportes_normalizar import (best_view, column_role, document_facts, group_components,
                                header_index, merge_pdf_tables, pdf_grid, separators, unit_name)

MAX_ROWS, MAX_COLS, MAX_CELLS = 5000, 50, 150000


def clean(value):
    if value is None:
        return ""
    if isinstance(value, (datetime, date)):
        return value.isoformat(sep=" ") if isinstance(value, datetime) else value.isoformat()
    return str(value).strip().replace("\x00", "")


def unit_header(header):
    match = re.search(r"\(([^()]{1,15})\)\s*$|\[([^\[\]]{1,15})\]\s*$", header)
    return unit_name((match.group(1) or match.group(2)).strip()) if match else ("%" if "%" in header else "")


def number_cell(value, header="", fmt="", locale=None):
    text = clean(value)
    result = {"text": text, "number": None, "unit": ""}
    if not text or isinstance(value, (bool, date, datetime)):
        return result
    if isinstance(value, (int, float)):
        if math.isfinite(value):
            result.update(number=float(value), unit=unit_header(header))
            if not result['unit']:
                currency = next((c for c in ('$', '€', '£') if c in fmt), '')
                literal = re.search(r'"([^"0#., ]{1,12})"', fmt)
                result['unit'] = currency or (literal.group(1) if literal else '')
            if "%" in fmt:
                result.update(number=float(value) * 100, unit="%", text=f"{value * 100:.8g}%")
        return result
    # Rangos, desigualdades y códigos conservan su significado textual.
    match = re.fullmatch(r"([+-]?\d[\d.,]*(?:[eE][+-]?\d+)?)\s*([%°µμa-zA-Z/$²³·⁻\-]{0,16})", text)
    if not match:
        return result
    digits, unit = match.groups()
    if re.fullmatch(r"0\d+", digits):
        return result
    if "," in digits and "." in digits:
        # La última marca determina decimales solo con agrupación válida.
        decimal, thousands = (",", ".") if digits.rfind(",") > digits.rfind(".") else (".", ",")
        if not re.fullmatch(r"[+-]?\d{1,3}(?:" + re.escape(thousands) + r"\d{3})+" + re.escape(decimal) + r"\d+", digits):
            return result
        digits = digits.replace(thousands, "").replace(decimal, ".")
    elif "," in digits:
        # 1,000 podría significar mil o uno: no se adivina.
        if locale == "comma_thousands" and re.fullmatch(r"[+-]?\d{1,3}(?:,\d{3})+", digits):
            digits = digits.replace(",", "")
        elif digits.count(",") != 1 or len(digits.split(",")[1]) == 3:
            return result
        else:
            digits = digits.replace(",", ".")
    elif locale == "dot_thousands" and re.fullmatch(r"[+-]?\d{1,3}(?:\.\d{3})+", digits):
        digits = digits.replace(".", "")
    elif digits.count(".") > 1:
        return result
    try:
        value = float(digits)
        if math.isfinite(value):
            result.update(number=value, unit=unit_name(unit) or unit_header(header))
    except ValueError:
        pass
    return result


def table_from_grid(grid, name, source, formats=None, row_refs=None, locale=None):
    while grid and not any(clean(c) for c in grid[0]):
        grid.pop(0)
        if formats:
            formats.pop(0)
        if row_refs:
            row_refs.pop(0)
    if not grid:
        return None
    width = max(len(r) for r in grid)
    if width > MAX_COLS or len(grid) > MAX_ROWS + 1:
        raise ValueError("La tabla supera 5,000 filas o 50 columnas. Divide el archivo antes de cargarlo.")
    # Omite títulos de una celda que preceden una cabecera real.
    locale = separators([c for row in grid for c in row]) or locale
    detected_header = header_index(grid)
    header_i = detected_header
    if header_i is None:
        header_i = 0
        for i, row in enumerate(grid[:8]):
            if sum(bool(clean(c)) for c in row) >= 2:
                header_i = i
                break
    first = grid[header_i]
    is_header = all(not isinstance(c, (int, float, date, datetime)) for c in first if c is not None)
    is_header = is_header and sum(bool(clean(c)) and number_cell(c, locale=locale)["number"] is None for c in first) >= max(1, sum(bool(clean(c)) for c in first) * .6)
    if detected_header is None and any(number_cell(c, locale=locale)["number"] is not None for c in first):
        is_header = False
    headers = [clean(first[i]) if i < len(first) else "" for i in range(width)] if is_header else [""] * width
    headers = [h or f"Columna {i+1}" for i, h in enumerate(headers)]
    start = header_i + 1 if is_header else header_i
    rows, source_rows = [], []
    for ri in range(start, len(grid)):
        raw = grid[ri]
        if not any(clean(c) for c in raw):
            continue
        cells = [number_cell(raw[i] if i < len(raw) else None, headers[i], formats[ri][i] if formats and i < len(formats[ri]) else "", locale) for i in range(width)]
        if any(len(c["text"]) > 8000 for c in cells):
            raise ValueError("Una celda contiene más de 8,000 caracteres. Separa ese contenido antes de generar el reporte.")
        rows.append(cells)
        source_rows.append(row_refs[ri] if row_refs else ri + 1)
    if not rows:
        return None
    # Algunas fichas separan el valor y su unidad en columnas distintas.
    unit_col = next((i for i, h in enumerate(headers) if re.fullmatch(r"unidad(?:es)?|unit(?:s)?|u\.?\s*m\.?", h, re.I)), None)
    if unit_col is None:
        known_units = {"kg", "g", "t", "L", "ml", "pza", "%", "°C", "°F", "m", "cm", "mm", "E48"}
        for ci, header in enumerate(headers):
            explicit_units = [row[ci]["text"] for row in rows if row[ci]["text"]]
            if header.startswith("Columna ") and explicit_units and all(unit_name(v) in known_units for v in explicit_units):
                unit_col = ci
                headers[ci] = "Unidad"
                break
    if unit_col is not None:
        for row in rows:
            for ci, cell in enumerate(row):
                if ci != unit_col and column_role(headers[ci]) != "id" and cell["number"] is not None and not cell["unit"]:
                    cell["unit"] = unit_name(row[unit_col]["text"])
    columns = []
    for ci, header in enumerate(headers):
        valid = [r[ci] for r in rows if r[ci]["number"] is not None]
        identifier = column_role(header) in ("id", "unit", "period")
        units = list(dict.fromkeys(c["unit"] for c in valid))
        columns.append({"name": header, "numeric": bool(valid) and not identifier, "units": units, "valid": len(valid)})
    return {"name": name, "source": source, "headers": headers, "columns": columns, "rows": rows, "source_rows": source_rows}


def parse_document(path, filename):
    ext = Path(filename).suffix.lower()
    tables, text_parts, warnings = [], [], []
    vision_images = []

    def add(grid, name, source, formats=None, row_refs=None, locale=None):
        table = table_from_grid(grid, name, source, formats, row_refs, locale)
        if table:
            tables.append(table)
        if len(tables) > 60 or sum(len(t["rows"]) for t in tables) > MAX_ROWS or sum(len(t["rows"]) * len(t["headers"]) for t in tables) > MAX_CELLS:
            raise ValueError("El documento supera el límite de 5,000 filas, 60 tablas o 150,000 celdas. Divide el archivo.")
        return table

    if ext in (".docx", ".xlsx"):
        with zipfile.ZipFile(path) as archive:
            if sum(f.file_size for f in archive.infolist()) > 100 * 1024 * 1024:
                raise ValueError("El archivo descomprimido supera 100 MB. Divide el documento.")
            if ext == '.xlsx':
                from PIL import Image
                candidates = []
                unsupported_images = 0
                for part in archive.infolist():
                    if not part.filename.startswith('xl/media/') or part.is_dir():
                        continue
                    if part.file_size > 3 * 1024 * 1024:
                        unsupported_images += 1
                        continue
                    raw = archive.read(part)
                    try:
                        with Image.open(io.BytesIO(raw)) as picture:
                            mime = {'PNG':'image/png', 'JPEG':'image/jpeg', 'WEBP':'image/webp'}.get(picture.format)
                            if not mime or picture.width * picture.height > 25000000:
                                unsupported_images += 1
                                continue
                            picture.verify()
                            candidates.append((picture.width * picture.height, mime, raw))
                    except Exception:
                        unsupported_images += 1
                total_bytes = 0
                for _, mime, raw in sorted(candidates, key=lambda c: c[0], reverse=True):
                    if len(vision_images) >= 3 or total_bytes + len(raw) > 3 * 1024 * 1024:
                        unsupported_images += 1
                        continue
                    total_bytes += len(raw)
                    vision_images.append('data:' + mime + ';base64,' + base64.b64encode(raw).decode('ascii'))
                if unsupported_images:
                    warnings.append(f"{unsupported_images} imágenes incrustadas no se incluyeron: se admiten hasta 3 imágenes PNG/JPEG/WebP y 3 MB en total para la síntesis visual.")
    if ext == ".xlsx":
        import openpyxl
        missing = 0
        # PHP entrega la carga como phpXXXX.tmp. Leer los bytes evita que
        # openpyxl confunda ese nombre temporal con el formato del documento.
        with open(path, 'rb') as data_stream, open(path, 'rb') as formula_stream:
            wb = openpyxl.load_workbook(data_stream, read_only=True, data_only=True)
            formula_wb = None
            try:
                formula_wb = openpyxl.load_workbook(formula_stream, read_only=True, data_only=False)
                for ws in wb.worksheets:
                    if ws.sheet_state != "visible":
                        warnings.append(f"La hoja oculta '{ws.title}' no se incluyó.")
                        continue
                    if ws.max_row > MAX_ROWS + 20 or ws.max_column > MAX_COLS:
                        raise ValueError(f"La hoja '{ws.title}' supera 5,000 filas o 50 columnas, incluidas las celdas con formato.")
                    grid, formats = [], []
                    formula_rows = formula_wb[ws.title].iter_rows()
                    for row, formula_row in zip(ws.iter_rows(), formula_rows):
                        grid.append([c.value for c in row])
                        formats.append([c.number_format for c in row])
                        missing += sum(1 for c, f in zip(row, formula_row) if f.data_type == "f" and c.value is None)
                    add(grid, ws.title, f"Hoja: {ws.title}", formats)
            finally:
                wb.close()
                if formula_wb is not None:
                    formula_wb.close()
        if missing:
            warnings.append(f"{missing} fórmulas no tienen un resultado guardado. Abre, recalcula y guarda el Excel; esos valores se muestran vacíos, no como cero.")
        warnings.append("Excel: se leen los valores guardados; las fórmulas no se recalculan en el servidor.")
    elif ext == ".docx":
        from docx import Document
        doc = Document(path)
        text_parts = [p.text for p in doc.paragraphs if p.text.strip()]
        for ti, table in enumerate(doc.tables):
            add([[c.text for c in r.cells] for r in table.rows], f"Tabla {ti+1}", f"Word, tabla {ti+1}")
    elif ext == ".pdf":
        import pdfplumber
        with pdfplumber.open(path) as pdf:
            if len(pdf.pages) > 40:
                raise ValueError("El PDF supera 40 páginas. Divide el documento.")
            page_texts = [page.extract_text() or "" for page in pdf.pages]
            document_locale = separators([token for text in page_texts for token in text.split()])
            empty_pages = 0
            for pi, (page, text) in enumerate(zip(pdf.pages, page_texts)):
                empty_pages += not bool(text.strip())
                text_parts.append(f"[Página {pi+1}]\n{text}")
                found = page.find_tables()
                if found:
                    grids = [pdf_grid(table, pi+1) for table in found]
                else:
                    found = page.extract_tables({"vertical_strategy": "text", "horizontal_strategy": "text", "min_words_vertical": 3}) or []
                    grids = [(grid, [f"p. {pi+1}, fila {ri+1}" for ri in range(len(grid))]) for grid in found]
                for ti, (grid, refs) in enumerate(grids):
                    if len(grid) >= 2 and max(map(len, grid), default=0) >= 2:
                        parsed = add(grid, f"Página {pi+1} · tabla {ti+1}", f"PDF, página {pi+1}, tabla {ti+1}", row_refs=refs, locale=document_locale)
                        if parsed:
                            parsed["pages"] = [pi+1]
            if empty_pages:
                warnings.append(f"{empty_pages} páginas no tienen texto extraíble. Los PDF escaneados necesitan OCR antes de generar tablas fiables.")
        warnings.append("PDF: revisa las filas extraídas en la vista previa, especialmente si la tabla ocupa varias páginas.")
        tables = merge_pdf_tables(tables)
    elif ext in (".csv", ".txt"):
        raw = Path(path).read_bytes()
        try:
            text = raw.decode("utf-8-sig")
        except UnicodeDecodeError:
            text = raw.decode("cp1252")
            warnings.append("El texto se leyó con codificación Windows-1252.")
        if "\x00" in text:
            raise ValueError("El archivo no es un texto válido.")
        if len(text) > 800000:
            raise ValueError("El texto supera 800,000 caracteres. Divide el archivo.")
        text_parts = [text]
        try:
            dialect = csv.Sniffer().sniff(text[:16000], delimiters=",;\t|")
            grid = list(csv.reader(io.StringIO(text), dialect))
            if len(grid) > 1 and len(grid[0]) >= 2:
                add(grid, "Datos del archivo", "Filas del archivo")
        except csv.Error:
            if ext == ".csv":
                raise ValueError("No se pudo reconocer el separador del CSV. Usa coma, punto y coma o tabulador.")
    else:
        raise ValueError("Formato no compatible. Usa PDF con texto, DOCX, XLSX, CSV o TXT.")
    full_text = "\n".join(text_parts)
    tables, components_grouped = group_components(tables, full_text)
    if components_grouped:
        warnings.append("Los componentes se agruparon por descripción y unidad en materias primas, empaques y servicios. Revisa la clasificación y las cantidades en las tablas; los campos vacíos no se interpretan como cero.")
    if not tables:
        pairs = []
        for line in full_text.splitlines():
            match = re.match(r"^\s*([^:\n]{2,100}):\s*(\S.*)$", line)
            if match:
                pairs.append([match.group(1), match.group(2)])
        if pairs:
            add([["Parámetro", "Valor"]] + pairs, "Parámetros del documento", "Campos identificados en el texto")
            paragraphs = [p.strip() for p in full_text.splitlines() if p.strip() and not p.startswith("[Página ")]
            add([["Texto extraído"]] + [[p] for p in paragraphs], "Texto extraído completo", "Texto del documento, conservado por línea")
            warnings.append("Los parámetros se identificaron por líneas con dos puntos. Consulta también la tabla 'Texto extraído completo' para revisar continuaciones y secciones sin tabla.")
        elif full_text.strip() and any(re.sub(r"\[Página \d+\]", "", t).strip() for t in text_parts):
            paragraphs = [p.strip() for p in full_text.splitlines() if p.strip() and not p.startswith("[Página ")]
            add([["Contenido del documento"]] + [[p] for p in paragraphs], "Contenido", "Texto extraído del documento")
        elif vision_images:
            add([["Contenido", "Lectura"], ["Imágenes incrustadas del Excel", "Activa la síntesis con IA para analizar el contenido visual."]], "Contenido visual", "Imágenes incrustadas del libro")
        else:
            raise ValueError("No se encontró texto ni tablas legibles. Si es un PDF escaneado, aplícale OCR y vuelve a cargarlo.")
    if not full_text:
        full_text = "\n".join(t["source"] + "\n" + " | ".join(t["headers"]) + "\n" + "\n".join(" | ".join(c["text"] for c in r) for r in t["rows"][:30]) for t in tables)
    facts = document_facts(full_text, number_cell, separators(full_text.split()))
    reading_summary = ""
    if components_grouped:
        singular = {"Materias primas": "materia prima", "Empaques": "empaque", "Servicios": "servicio", "Otros componentes": "otro componente"}
        groups = [f'{len(t["rows"])} {singular[t["name"]] if len(t["rows"]) == 1 else t["name"].lower()}' for t in tables if t.get("component_group")]
        group_text = ", ".join(groups[:-1]) + " y " + groups[-1] if len(groups) > 1 else groups[0]
        reading_summary = ("Se identificaron " + group_text + ". " +
                           "Las cantidades planificadas y las cantidades de salida se conservan por separado. " +
                           "Los campos vacíos indican que no hay un dato registrado.")
    return {"filename": filename, "tables": tables, "warnings": list(dict.fromkeys(warnings)), "context": full_text[:12000], "context_partial": len(full_text) > 12000, "summary": "", "summary_kind": "local", "vision_images": vision_images, "facts": facts, "reading_summary": reading_summary}


def configure(report, settings=None):
    settings = settings or {}
    views = [best_view(t) for t in report["tables"]]
    recommended = max(range(len(views)), key=lambda i: views[i][0])
    ti = int(settings.get("table", recommended))
    if ti < 0 or ti >= len(report["tables"]):
        raise ValueError("Tabla no válida.")
    table = report["tables"][ti]
    view = views[ti][1] or {}
    candidates = [i for i, c in enumerate(table["columns"]) if c["numeric"]]
    measure = int(settings.get("measure", view.get("measure", candidates[0] if candidates else -1)))
    if measure not in candidates:
        measure = -1
    category = int(settings.get("category", view.get("category", next((i for i in range(len(table["headers"])) if i != measure), 0))))
    if not 0 <= category < len(table["headers"]):
        raise ValueError("Columna de categoría no válida.")
    aggregation = settings.get("aggregation", view.get("aggregation", "rows") if "measure" not in settings else "rows")
    kind = settings.get("kind", "bar")
    if aggregation not in ("rows", "sum", "average", "count") or kind not in ("bar", "line"):
        raise ValueError("Configuración de gráfica no válida.")
    units = table["columns"][measure]["units"] if measure >= 0 else []
    unit = settings.get("unit", view.get("unit") if view.get("measure") == measure else (units[0] if len(units) == 1 else None))
    if unit is not None and unit not in units and aggregation != "count":
        raise ValueError("Unidad no válida.")
    excluded, missing = 0, 0
    samples, groups = [], OrderedDict()
    reason = ""
    if measure < 0 and aggregation != "count":
        reason = "No hay valores numéricos comparables. Se conserva la información en la tabla."
    elif unit is None and len(units) > 1 and aggregation != "count":
        reason = "La columna contiene unidades distintas. Selecciona una unidad para compararla."
    else:
        for ri, row in enumerate(table["rows"]):
            if any(re.match(r"^(?:gran\s+total|total(?:es)?|subtotal(?:es)?)(?:\s|:|$)", c["text"], re.I) for c in row if c["text"]):
                excluded += 1
                continue
            label = row[category]["text"]
            if not label:
                missing += 1
                continue
            cell = row[measure] if measure >= 0 else None
            if aggregation != "count" and (cell["number"] is None or cell["unit"] != unit):
                missing += 1
                continue
            value = 1 if aggregation == "count" else cell["number"]
            samples.append(value)
            if aggregation == "rows":
                groups[f"{ri}"] = {"label": label, "value": value, "rows": [table["source_rows"][ri]], "count": 1}
            else:
                group = groups.setdefault(label, {"label": label, "value": 0, "rows": [], "count": 0})
                group["value"] += value
                group["count"] += 1
                group["rows"].append(table["source_rows"][ri])
        for group in groups.values():
            if aggregation == "average":
                group["value"] /= group["count"]
        minimum_points = 1 if table.get("component_group") and kind == "bar" else 2
        if len(groups) < minimum_points:
            reason = "Se necesitan al menos dos valores o categorías comparables para dibujar una gráfica."
            if len(groups) == 1 and kind == "line":
                reason = "Hay un solo valor comparable. Elige barras para representarlo; una línea necesita al menos dos valores."
    all_points = list(groups.values())
    points = all_points[:25]
    metric = "Número de registros" if aggregation == "count" else (table["headers"][measure] if measure >= 0 else "Sin medida")
    labels = {"rows": "Valores por fila", "sum": "Suma por categoría", "average": "Promedio por categoría", "count": "Conteo por categoría"}
    chart = {"available": not reason, "reason": reason, "points": points, "total_points": len(all_points), "metric": metric, "unit": "registros" if aggregation == "count" else (unit or ""), "title": labels[aggregation] + ": " + metric, "excluded_totals": excluded, "omitted": missing, "kind": kind, "source": table["source"]}
    if table.get("component_group") and aggregation == "rows":
        chart["title"] = metric + " por componente"
    stats = {"valid": len(samples), "min": min(samples) if samples else None, "max": max(samples) if samples else None, "average": sum(samples) / len(samples) if samples else None, "sum": sum(samples) if samples else None}
    report.update(settings={"table": ti, "category": category, "measure": measure, "aggregation": aggregation, "unit": unit, "kind": kind}, chart=chart, stats=stats)
    if set(settings).issubset({"table"}) and chart["available"]:
        report["selection_note"] = ("Se seleccionaron automáticamente la tabla «" + table["name"] + "», las categorías «" +
                                    table["headers"][category] + "» y " +
                                    ("el conteo de registros." if aggregation == "count" else
                                     "«" + metric + "»" + (" en " + unit if unit else "") + ".") +
                                    " Puedes cambiar la selección y revisar sus filas de origen.")
    else:
        report["selection_note"] = ""
    return report


def pdf_report(report, output):
    from html import escape
    from reportlab.lib import colors
    from reportlab.lib.pagesizes import A4, landscape
    from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
    from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle, PageBreak, KeepTogether
    from reportlab.graphics.shapes import Drawing, Rect, String, Line, PolyLine, Circle
    from reportlab.pdfbase import pdfmetrics
    from reportlab.pdfbase.ttfonts import TTFont
    font_pairs = [
        ('C:/Windows/Fonts/arial.ttf', 'C:/Windows/Fonts/arialbd.ttf'),
        ('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
         '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'),
    ]
    fonts = next((pair for pair in font_pairs if all(Path(f).is_file() for f in pair)), None)
    if fonts is None:
        raise RuntimeError('No están disponibles las fuentes para generar el reporte PDF.')
    pdfmetrics.registerFont(TTFont('Reportes', fonts[0]))
    pdfmetrics.registerFont(TTFont('Reportes-Bold', fonts[1]))
    pdfmetrics.registerFontFamily('Reportes', normal='Reportes', bold='Reportes-Bold', italic='Reportes', boldItalic='Reportes-Bold')
    styles = getSampleStyleSheet()
    for style in styles.byName.values():
        if hasattr(style, 'fontName'):
            style.fontName = 'Reportes-Bold' if 'Bold' in style.fontName else 'Reportes'
    styles['Heading2'].keepWithNext = True
    styles.add(ParagraphStyle(name="CellReport", fontName="Reportes", fontSize=8, leading=11, wordWrap="CJK"))
    styles.add(ParagraphStyle(name="NoteReport", fontName="Reportes", fontSize=9, leading=13, textColor=colors.HexColor("#475569")))
    styles.add(ParagraphStyle(name="SourceReport", parent=styles['NoteReport'], keepWithNext=True))
    def p(text, style="Normal"):
        return Paragraph(escape(str(text)).replace("\n", "<br/>"), styles[style])
    story = [p("Reporte del documento", "Title"), p(report["filename"], "Heading2"), p("Generado: " + report.get("created", ""), "NoteReport"), Spacer(1, 12)]
    if report.get("summary"):
        story += [p("Síntesis" + (" con IA" if report.get("summary_kind") == "ia" else " del archivo"), "Heading2"), p(report["summary"]), Spacer(1, 12)]
    if report.get("facts"):
        facts = Table([[p(f["label"], "CellReport"), p(f["value"], "CellReport")] for f in report["facts"]], colWidths=[220, 520], hAlign="LEFT")
        facts.setStyle(TableStyle([("VALIGN", (0,0), (-1,-1), "TOP"), ("BACKGROUND", (0,0), (0,-1), colors.HexColor("#edf5f2")), ("BOTTOMPADDING", (0,0), (-1,-1), 7), ("TOPPADDING", (0,0), (-1,-1), 7)]))
        story += [p("Datos identificados", "Heading2"), facts, Spacer(1, 12)]
    for warning in report.get("warnings", []):
        story += [p(warning, "NoteReport"), Spacer(1, 5)]
    chart = report["chart"]
    chart_start = len(story)
    story += [p(chart["title"], "Heading2"), p(chart["source"], "SourceReport")]
    if report.get("selection_note"):
        story += [p(report["selection_note"], "NoteReport"), Spacer(1, 8)]
    if chart["available"]:
        points = chart["points"]
        h = max(64, len(points) * 16 + 40)
        d = Drawing(740, h)
        lo = min(0, min(v["value"] for v in points))
        hi = max(0, max(v["value"] for v in points))
        span = hi - lo or 1
        if chart["kind"] == "line":
            d = Drawing(740, 205)
            coordinates = []
            for tick in range(5):
                value = lo + span * tick / 4
                yy = 40 + tick * 35
                d.add(Line(65, yy, 700, yy, strokeColor=colors.HexColor('#e2e8f0')))
                d.add(String(0, yy - 3, f'{value:.6g}', fontName='Reportes', fontSize=8))
            for i, item in enumerate(points):
                xx, yy = 65 + i / (len(points) - 1) * 635, 40 + (item['value'] - lo) / span * 140
                coordinates += [xx, yy]
                d.add(Circle(xx, yy, 2.5, fillColor=colors.HexColor('#167664'), strokeColor=None))
                if i % max(1, math.ceil(len(points) / 8)) == 0 or i == len(points) - 1:
                    d.add(String(xx, 20, item['label'][:14], fontName='Reportes', fontSize=7, textAnchor='end' if i == len(points)-1 else 'start'))
            d.add(PolyLine(coordinates, strokeColor=colors.HexColor('#167664'), strokeWidth=1.5, fillColor=None))
            story += [d, p('Líneas en el orden del archivo. Unidad: ' + (chart['unit'] or 'no especificada') + '.', 'NoteReport')]
        else:
            x0 = 240 + (-lo / span) * 400
            d.add(Line(x0, 20, x0, h - 12, strokeColor=colors.HexColor("#94a3b8")))
            for i, item in enumerate(points):
                y = h - 30 - i * 16
                label = item["label"]
                if len(label) > 43:
                    label = label[:40] + "..."
                d.add(String(0, y + 3, label, fontName="Reportes", fontSize=8))
                x = 240 + ((item["value"] - lo) / span) * 400
                d.add(Rect(min(x0, x), y, max(abs(x - x0), .8), 12, fillColor=colors.HexColor("#167664"), strokeColor=None))
                d.add(String(650, y + 3, f'{item["value"]:.8g} {chart["unit"]}', fontName="Reportes", fontSize=8))
            story += [d]
    else:
        story += [p(chart["reason"], "NoteReport")]
    if chart["total_points"] > 25:
        story += [p(f"La gráfica muestra las primeras 25 de {chart['total_points']} categorías en orden de origen. Los datos completos están en el CSV.", "NoteReport")]
    story += [p(f"Totales/subtotales excluidos de la gráfica: {chart['excluded_totals']}. Filas sin categoría, sin valor numérico o con otra unidad: {chart['omitted']}.", "NoteReport"), Spacer(1, 14)]
    if len(chart["points"]) <= 12:
        story[chart_start:] = [KeepTogether(story[chart_start:])]
    for ti, table in enumerate(report["tables"]):
        story += [p(table["name"], "Heading2"), p(table["source"], "SourceReport")]
        # Exporta todas las columnas en bloques, conservando la primera como referencia.
        width = len(table["headers"])
        blocks = [list(range(width))] if width <= 7 else [[0] + list(range(i, min(i+6, width))) for i in range(1, width, 6)]
        for cols in blocks:
            displayed = table["rows"][:150]
            data = [[p(table["headers"][i], "CellReport") for i in cols]]
            for row in displayed:
                data.append([p(row[i]["text"][:350] + (" [contenido largo: ver CSV]" if len(row[i]["text"]) > 350 else ""), "CellReport") for i in cols])
            tab = Table(data, colWidths=[740 / len(cols)] * len(cols), repeatRows=1, hAlign="LEFT")
            tab.setStyle(TableStyle([("BACKGROUND", (0,0), (-1,0), colors.HexColor("#e2e8f0")), ("VALIGN", (0,0), (-1,-1), "TOP"), ("BOTTOMPADDING", (0,0), (-1,-1), 4), ("TOPPADDING", (0,0), (-1,-1), 4), ("LINEBELOW", (0,0), (-1,0), .7, colors.HexColor("#94a3b8")), ("ROWBACKGROUNDS", (0,1), (-1,-1), [colors.white, colors.HexColor("#f8fafc")])]))
            story += [tab, Spacer(1, 12)]
        if len(table["rows"]) > 150:
            story += [p(f"PDF: primeras 150 de {len(table['rows'])} filas. Descarga el CSV de esta tabla para obtener todas las filas.", "NoteReport")]
    def footer(canvas, doc):
        canvas.saveState()
        canvas.setFont("Reportes", 8)
        canvas.setFillColor(colors.HexColor("#64748b"))
        canvas.drawString(48, 24, "Sistema de Gestión | " + report["filename"][:95])
        canvas.drawRightString(790, 24, str(doc.page))
        canvas.restoreState()
    SimpleDocTemplate(output, pagesize=landscape(A4), leftMargin=48, rightMargin=48, topMargin=36, bottomMargin=42, title="Reporte: " + report["filename"]).build(story, onFirstPage=footer, onLaterPages=footer)
    return {"ok": True}


def main():
    request = json.load(sys.stdin)
    action = request.get("action")
    if action == "parse":
        report = configure(parse_document(request["path"], request["filename"]))
        result = {"ok": True, "report": report}
    elif action == "configure":
        result = {"ok": True, "report": configure(request["report"], request["settings"])}
    elif action == "pdf":
        result = pdf_report(request["report"], request["output"])
    else:
        raise ValueError("Acción no válida.")
    print(json.dumps(result, ensure_ascii=True, allow_nan=False))


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(json.dumps({"ok": False, "error": str(error) if isinstance(error, ValueError) else "No se pudo leer el documento. Comprueba que no esté dañado, cifrado o protegido."}, ensure_ascii=True))
        sys.exit(1)
