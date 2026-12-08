"""Organiza la lectura del documento sin modificar el archivo de origen."""
import copy
import re
import unicodedata
from collections import Counter, OrderedDict
from difflib import SequenceMatcher


def key(value):
    value = unicodedata.normalize("NFKD", str(value or "").lower())
    return re.sub(r"[^a-z0-9]+", " ", "".join(c for c in value if not unicodedata.combining(c))).strip()


def column_role(header):
    text = key(header)
    compact = text.replace(" ", "")
    if re.search(r"\b(unidad|unidades|unit|units|u m)\b", text):
        return "unit"
    if re.search(r"\b(id|codigo|code|folio|sku|lote|lot|telefono|almacen|warehouse|ano|year)\b", text):
        return "id"
    if re.search(r"\b(planificada|planificado|programada|planeada|planned)\b", text):
        return "planned"
    if re.search(r"\b(salida|consumida|consumido|consumption)\b", text):
        return "issued"
    if re.search(r"\b(cantidad|quantity|qty|ctd|ctds|peso|importe|monto|valor|value|resultado|medicion|humedad|paro|existencias|stock)\b", text):
        return "measure"
    if re.search(r"\b(descripcion|description|componente|material|producto|concepto|parametro|ingrediente)\b", text):
        return "label"
    if re.search(r"\b(fecha|date|mes|month|semana|week|dia|periodo)\b", text):
        return "period"
    if re.search(r"\b(estado|status|area|departamento|categoria|category|tipo)\b", text):
        return "group"
    if re.search(r"\b(salida|consumida|consumido|consumption)\b", text):
        return "issued"
    if re.search(r"\b(planificada|planificado|programada|planeada|planned|objetivo|plan)\b", text):
        return "planned"
    if re.search(r"\b(cantidad|quantity|qty|ctd|ctds|peso|produccion|produced|importe|monto|valor|value|resultado|medicion|humedad|paro)\b", text):
        return "measure"
    if not text or str(header).strip() in ("#", "N°", "Nº"):
        return "id" if str(header).strip() else ""
    if re.search(r"\b(id|codigo|code|folio|sku|lote|lot|telefono|almacen|warehouse|ano|year)\b", text):
        return "id"
    if (("id" in compact or "numero" in compact) and "art" in compact) or text in ("articulo", "item", "num", "no"):
        return "id"
    return ""


def unit_name(unit):
    text = str(unit or "").strip()
    normalized = key(text).replace(" ", "")
    return {"kgm": "kg", "kgs": "kg", "kg": "kg", "kilogramos": "kg",
            "kilogramo": "kg", "grm": "g", "grs": "g", "gr": "g",
            "ltr": "L", "lt": "L", "litros": "L", "litro": "L",
            "pza": "pza", "pzas": "pza", "pieza": "pza", "piezas": "pza"}.get(normalized, text)


def separators(values):
    """Solo resuelve agrupadores cuando hay evidencia del formato decimal."""
    tokens = []
    for value in values:
        if not isinstance(value, str):
            continue
        match = re.fullmatch(r"\s*([+-]?\d[\d.,]*)\s*[%°µμa-zA-Z/$²³·⁻\-]*\s*", value)
        if match:
            tokens.append(match.group(1))
    us = any(re.fullmatch(r"[+-]?\d{1,3}(?:,\d{3})+\.\d+", t) for t in tokens)
    eu = any(re.fullmatch(r"[+-]?\d{1,3}(?:\.\d{3})+,\d+", t) for t in tokens)
    dot = any(re.fullmatch(r"[+-]?\d+\.\d{1,2}", t) for t in tokens)
    comma = any(re.fullmatch(r"[+-]?\d+,\d{1,2}", t) for t in tokens)
    if (us or dot) and not (eu or comma):
        return "comma_thousands"
    if (eu or comma) and not (us or dot):
        return "dot_thousands"
    return None


def header_index(grid):
    candidates = []
    for index, row in enumerate(grid[:20]):
        cells = [str(c).strip() for c in row if c is not None and str(c).strip()]
        if len(cells) < 2:
            continue
        roles = [column_role(c) for c in cells]
        known = sum(bool(r) for r in roles)
        # Encabezados con valores (fecha, hora, códigos) suelen ser metadatos.
        all_text = sum(not bool(re.match(r"^[+-]?\d", c)) for c in cells) / len(cells)
        if known >= 2 and all_text >= .6:
            score = known * 4 + len(cells) * .15 - index * .12
            candidates.append((score, index))
    return max(candidates)[1] if candidates else None


def pdf_grid(table, page_number):
    """Coalesce celdas superpuestas que PDF exportados dibujan dos veces."""
    raw = table.extract()
    result, refs, spans, line_spans = [], [], [], []
    for index, row in enumerate(raw):
        boxes = [c for c in table.rows[index].cells if c]
        if not boxes:
            continue
        top, bottom = min(c[1] for c in boxes), max(c[3] for c in boxes)
        line_box = min(boxes, key=lambda c: c[3] - c[1])
        line_top, line_bottom = line_box[1], line_box[3]
        values = [str(c).strip() if c is not None else "" for c in row]
        header_continuation = (result and any(column_role(c) == "unit" for c in values)
                               and sum(bool(column_role(c)) for c in result[-1]) >= 2
                               and not any(re.fullmatch(r"[+-]?\d[\d.,]*", c) for c in values))
        same_line = (line_spans and line_top >= line_spans[-1][0] - .5
                     and line_bottom <= line_spans[-1][1] + .5)
        if spans and top >= spans[-1][0] - .5 and bottom <= spans[-1][1] + .5 and (same_line or header_continuation):
            previous = result[-1]
            for ci, value in enumerate(values):
                if not value or value in previous:
                    continue
                if ci >= len(previous):
                    previous.extend([""] * (ci + 1 - len(previous)))
                if not previous[ci]:
                    previous[ci] = value
                elif value not in previous[ci]:
                    previous[ci] += " " + value
            continue
        result.append(values)
        refs.append(f"p. {page_number}, fila {index+1}")
        spans.append((top, bottom))
        line_spans.append((line_top, line_bottom))
    if not result:
        return [], []
    used = [ci for ci in range(max(map(len, result)))
            if any(ci < len(row) and row[ci] for row in result)]
    result = [[row[ci] if ci < len(row) else "" for ci in used] for row in result]
    roles = [column_role(c) for c in result[0]]
    component_header = "label" in roles and "unit" in roles and "id" in roles
    if component_header:
        names = {"unit": "Unidad", "label": "Componente", "planned": "Cantidad planificada",
                 "issued": "Cantidad de salida"}
        for ci, value in enumerate(result[0]):
            role = roles[ci]
            compact = key(value).replace(" ", "")
            if role == "" and "issued" in roles:
                if max(SequenceMatcher(None, compact, alias).ratio()
                       for alias in ("ctdplanificada", "cantidadplanificada", "ctdmedidaplanificada")) >= .58:
                    role = "planned"
            if role in names:
                result[0][ci] = names[role]
            elif "almacen" in key(value):
                result[0][ci] = "Almacén"
            elif "art" in key(value) and role == "id":
                result[0][ci] = "Artículo"
    return result, refs


def merge_pdf_tables(tables):
    result = []
    for table in tables:
        signature = tuple(key(h) for h in table["headers"])
        pages = table.get("pages", [])
        previous = next((t for t in reversed(result)
                         if tuple(key(h) for h in t["headers"]) == signature
                         and len(signature) >= 3 and pages and t.get("pages")
                         and pages[0] == t["pages"][-1] + 1
                         and any(c["numeric"] for c in t["columns"])), None)
        if previous is None:
            result.append(table)
            continue
        previous["rows"].extend(table["rows"])
        previous["source_rows"].extend(table["source_rows"])
        previous["pages"] += [p for p in pages if p not in previous["pages"]]
        previous["source"] = "PDF, páginas " + ", ".join(map(str, previous["pages"]))
        for ci, column in enumerate(previous["columns"]):
            extra = table["columns"][ci]
            column["numeric"] |= extra["numeric"]
            column["valid"] += extra["valid"]
            column["units"] = list(dict.fromkeys(column["units"] + extra["units"]))
    return result


def component_group(description, unit):
    text = key(description)
    if re.search(r"\b(tarifa|servicio|mano de obra|honorarios|labor|maquila)\b", text) or unit.upper() == "E48":
        return "Servicios"
    if re.search(r"\b(bolsa|costal|empaque|envase|etiqueta|caja|tarima|saco|frasco|bote|embalaje)\b", text):
        return "Empaques"
    if re.search(r"\b(mp|materia prima|ingrediente)\b", text) or unit_name(unit) in ("kg", "g", "t", "L", "ml"):
        return "Materias primas"
    return "Otros componentes"


def group_components(tables, context):
    if not re.search(r"orden\s+de\s+fabricaci[oó]n|production\s+order", context, re.I):
        return tables, False
    result, grouped = [], False
    for table in tables:
        roles = [column_role(h) for h in table["headers"]]
        if not ("label" in roles and "unit" in roles and ("planned" in roles or "issued" in roles)):
            result.append(table)
            continue
        label_i, unit_i = roles.index("label"), roles.index("unit")
        groups = OrderedDict()
        for ri, row in enumerate(table["rows"]):
            label, unit = row[label_i]["text"], row[unit_i]["text"]
            if not label:
                continue
            name = component_group(label, unit)
            group = groups.setdefault(name, {"rows": [], "refs": []})
            group["rows"].append(row)
            group["refs"].append(table["source_rows"][ri])
        if not groups:
            result.append(table)
            continue
        grouped = True
        for name, group in groups.items():
            current = copy.deepcopy(table)
            current.update(name=name, rows=group["rows"], source_rows=group["refs"], component_group=name)
            group_pages = sorted({int(match.group(1)) for ref in group["refs"]
                                  if (match := re.match(r"p\.\s*(\d+)", str(ref)))})
            if group_pages:
                current["pages"] = group_pages
                current["source"] = ("PDF, página " if len(group_pages) == 1 else "PDF, páginas ") + ", ".join(map(str, group_pages)) + " · " + name.lower()
            else:
                current["source"] = table["source"] + " · " + name.lower()
            for ci, column in enumerate(current["columns"]):
                valid = [r[ci] for r in current["rows"] if r[ci]["number"] is not None]
                column["valid"] = len(valid)
                column["numeric"] = bool(valid) and column_role(column["name"]) not in ("id", "unit", "period")
                column["units"] = list(dict.fromkeys(c["unit"] for c in valid))
            result.append(current)
    if grouped:
        order = {"Materias primas": 0, "Empaques": 1, "Servicios": 2, "Otros componentes": 3}
        result.sort(key=lambda t: order.get(t.get("component_group"), 10))
    return result, grouped


def best_view(table):
    headers, rows = table["headers"], table["rows"]
    roles = [column_role(h) for h in headers]
    candidates = []
    for mi, column in enumerate(table["columns"]):
        if not column["numeric"] or roles[mi] in ("id", "unit", "period"):
            continue
        for ci in range(len(headers)):
            if ci == mi or roles[ci] in ("unit", "id"):
                continue
            category_score = {"label": 8, "period": 7, "group": 6}.get(roles[ci], 0)
            # Evita elegir otra cantidad como nombre de las barras.
            if table["columns"][ci]["numeric"] and category_score == 0:
                continue
            by_unit = Counter(r[mi]["unit"] for r in rows if r[ci]["text"] and r[mi]["number"] is not None
                              and not any(re.match(r"^(?:gran\s+total|total(?:es)?|subtotal(?:es)?)(?:\s|:|$)", c["text"], re.I) for c in r))
            for unit, count in by_unit.items():
                if count < (1 if table.get("component_group") else 2):
                    continue
                measure_score = {"planned": 7, "measure": 5, "issued": 4}.get(roles[mi], 0)
                group_score = 12 if table.get("component_group") == "Materias primas" else 0
                score = category_score + measure_score + group_score + min(count, 25) * .4 + count / max(1, len(rows))
                candidates.append((score, {"category": ci, "measure": mi, "unit": unit, "aggregation": "rows"}))
    if candidates:
        return max(candidates, key=lambda item: item[0])
    # Un conteo es útil para registros de estado/área aunque no haya cantidades.
    for ci, role in enumerate(roles):
        if role != "group":
            continue
        labels = [r[ci]["text"] for r in rows if r[ci]["text"]]
        if 2 <= len(set(labels)) < len(labels) and len(labels) >= 3:
            return 3 + len(labels) * .05, {"category": ci, "measure": -1, "unit": None, "aggregation": "count"}
    return -1, None


def document_facts(context, parse_number, locale):
    if not re.search(r"orden\s+de\s+fabricaci[oó]n|production\s+order", context, re.I):
        return []
    facts = []
    order = re.search(r"(?:orden\s+de\s+fabricaci[oó]n|production\s+order)\s*[:#]?\s*(\d+)", context, re.I)
    if order:
        facts.append({"label": "Orden de fabricación", "value": order.group(1)})
    planned = re.search(r"Cantidad\s+planificada\s*:?\s*([\d.,]+)\s*([A-Za-z]+)", context, re.I)
    if planned:
        cell = parse_number(planned.group(1), locale=locale)
        if cell["number"] is not None:
            facts.append({"label": "Cantidad planificada", "value": f'{cell["number"]:,.8g} {unit_name(planned.group(2))}'})
    state = re.search(r"Status\s+de\s+pedido\s+([^\n]+)", context, re.I)
    if state:
        facts.append({"label": "Estado de la orden", "value": state.group(1).strip()[:60]})
    completed = re.search(r"Cantidad\s+completa\s*:\s*([^\n]*)", context, re.I)
    if completed and not re.search(r"\d", completed.group(1)):
        facts.append({"label": "Producción completada", "value": "Sin dato registrado"})
    return facts
