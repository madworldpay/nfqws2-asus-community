"""Generate the ASUS Lighttpd include from the packaged Vite asset names."""

from collections.abc import Iterable
from pathlib import Path
import re


ASSET_LEAF = r"[A-Za-z0-9_][A-Za-z0-9_.-]*[.][A-Za-z0-9_-]{8}[.](?:js|css)"


def render_route(names: Iterable[str]) -> bytes:
    factory = sorted(names)
    if not 1 <= len(factory) <= 127 or len(set(factory)) != len(factory):
        raise ValueError('Invalid ASUS factory panel asset count')
    if any(len(name) > 255 or re.fullmatch(ASSET_LEAF, name) is None for name in factory):
        raise ValueError('Invalid ASUS factory panel asset name')

    # The leaf grammar leaves only dots special outside a regex character class.
    exclude = '|'.join(name.replace('.', '[.]') for name in factory)
    template = Path(__file__).with_name('route.conf').read_text(encoding='ascii')
    return template.replace('@ASSET_LEAF@', ASSET_LEAF).replace('@FACTORY_ASSETS@', exclude).encode('ascii')
