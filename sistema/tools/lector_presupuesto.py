"""Perfiles de entrada para resumir sin alterar el texto ni el original."""
import base64
import io
import re
from PIL import Image

def sample_text(text, limit):
    if len(text) <= limit:
        return text
    parts = re.split(r'(?=\[Página \d+\])', text)
    parts = [part.strip() for part in parts if part.strip()]
    budget = max(1, (limit - 2 * len(parts)) // max(1, len(parts)))
    selected = []
    for part in parts:
        if len(part) <= budget:
            selected.append(part)
            continue
        lines = [line.strip() for line in part.splitlines() if line.strip()]
        ranked = []
        for index, line in enumerate(lines):
            score = 200 if index == 0 else 0
            if re.search(r'\b(no|nunca|riesgo|peligro|advertencia|precaución|seguridad|prohibido|desconectar)\b', line, re.I): score += 50
            if re.search(r'\d|paso|configura|conexión|instala|comproba|verifica|resultado|mantenimiento', line, re.I): score += 10
            if index < 5: score += 5
            ranked.append((score, index, line))
        used = 0
        chosen = []
        for _, index, line in sorted(ranked, key=lambda item:(-item[0], item[1])):
            if used + len(line) + 1 <= budget:
                chosen.append((index, line)); used += len(line) + 1
        if not chosen:
            chosen = [(0, part[:max(1, budget - 20)] + ' [lectura parcial]')]
        selected.append('\n'.join(line for _, line in sorted(chosen)))
    return '\n\n'.join(selected)[:limit]

def resize_source(source, side):
    prefix, encoded = source['url'].split(',', 1)
    with Image.open(io.BytesIO(base64.b64decode(encoded))) as image:
        image.load()
        picture = image.convert('RGB')
        picture.thumbnail((side, side), Image.Resampling.LANCZOS)
        output = io.BytesIO()
        if 'png' in prefix:
            picture.save(output, format='PNG', optimize=True)
            mime = 'image/png'
        else:
            picture.save(output, format='JPEG', quality=90, optimize=True)
            mime = 'image/jpeg'
        if output.tell() > 900000:
            output = io.BytesIO(); picture.save(output, format='JPEG', quality=88, optimize=True); mime = 'image/jpeg'
        return {'url':'data:'+mime+';base64,'+base64.b64encode(output.getvalue()).decode('ascii'),'fuente':source['fuente'],'ancho':picture.width,'alto':picture.height}

def reader_profile(text, images):
    count = len(images)
    side = 1024 if count >= 3 else 1152 if count == 2 else 1400
    limit = 7000 if count >= 3 else 8000 if count == 2 else 9500 if count else 16000
    primary = sample_text(text, limit)
    reduced = sample_text(text, 4000)
    return {'texto_ia':primary,'imagenes':[resize_source(image,side) for image in images],
            'texto_ia_reducido':reduced,'imagenes_reducidas':[resize_source(image,768) for image in images[:2]],
            'advertencias_ia':(['Síntesis basada en fragmentos representativos de todas las páginas con texto; el texto extraído completo y el original se conservan.'] if len(primary)<len(text) else []),
            'cobertura_entrada':{'caracteres_totales':len(text),'caracteres_ia':len(primary),'caracteres_reducidos':len(reduced)}}
