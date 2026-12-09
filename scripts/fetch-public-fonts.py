"""Download subsetted variable Google Fonts for self-hosting under public/fonts/.

Prints the @font-face blocks to keep in resources/css/shared.css in sync.
"""

import re
import urllib.request
from pathlib import Path

UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36"
OUT = Path(__file__).resolve().parent.parent / "public" / "fonts"
FAMILIES = {
    "fraunces": (
        "https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,SOFT,WONK,wght"
        "@0,9..144,50,0,100..900;1,9..144,50,0,100..900&display=swap",
        {"latin", "latin-ext"},
    ),
    "figtree": (
        "https://fonts.googleapis.com/css2?family=Figtree:ital,wght@0,300..900;1,300..900&display=swap",
        {"latin", "latin-ext"},
    ),
    "noto-naskh-arabic": (
        "https://fonts.googleapis.com/css2?family=Noto+Naskh+Arabic:wght@400..700&display=swap",
        {"arabic", "latin"},
    ),
}


def fetch(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    return urllib.request.urlopen(req, timeout=60).read()


faces = []
for slug, (css_url, keep_subsets) in FAMILIES.items():
    css = fetch(css_url).decode()
    blocks = re.findall(r"/\*\s*([\w-]+)\s*\*/\s*@font-face\s*\{(.*?)\}", css, re.S)
    for subset, body in blocks:
        if subset not in keep_subsets:
            continue
        m_url = re.search(r"url\((https://[^)]+\.woff2)\)", body)
        m_style = re.search(r"font-style:\s*(\w+)", body)
        m_weight = re.search(r"font-weight:\s*([\d ]+)", body)
        m_range = re.search(r"unicode-range:\s*([^;]+);", body)
        style = m_style.group(1) if m_style else "normal"
        fname = f"{slug}-{subset}-{style}.woff2"
        (OUT / fname).write_bytes(fetch(m_url.group(1)))
        fam = re.search(r"font-family: '([^']+)'", body).group(1)
        face = ["@font-face {"]
        face.append(f"    font-family: '{fam}';")
        face.append(f"    font-style: {style};")
        face.append(f"    font-weight: {m_weight.group(1).strip()};")
        face.append("    font-display: swap;")
        face.append(f"    src: url(/fonts/{fname}) format('woff2');")
        if m_range:
            face.append(f"    unicode-range: {m_range.group(1).strip()};")
        face.append("}")
        faces.append("\n".join(face))

print("\n\n".join(faces))
