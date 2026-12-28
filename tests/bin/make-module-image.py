"""Draws resources/module_image.png (256 x 256), in the style of the other
modules of the author: white flat icon on blue, one red accent.

A page with the bubble of a conversation; the red accent is the arrow of the
download.

Usage, from the module root (Pillow needed):
    python tests/bin/make-module-image.py
"""
from pathlib import Path

from PIL import Image, ImageDraw

SIZE = 256
SCALE = 4  # drawn larger and reduced, for smooth edges
BLUE = (32, 94, 166)
WHITE = (255, 255, 255)
RED = (232, 93, 93)
OUT = Path(__file__).resolve().parents[2] / 'resources' / 'module_image.png'


def s(*values):
    return [v * SCALE for v in values]


img = Image.new('RGB', (SIZE * SCALE, SIZE * SCALE), BLUE)
d = ImageDraw.Draw(img)

# The page, with its folded corner.
d.rounded_rectangle(s(58, 34, 190, 214), radius=12 * SCALE, fill=WHITE)
d.polygon([tuple(s(*p)) for p in [(152, 34), (191, 34), (191, 73)]], fill=BLUE)
d.polygon([tuple(s(*p)) for p in [(152, 34), (152, 73), (191, 73)]], fill=(176, 203, 234))

# The conversation: a bubble with two lines of text, and an answer.
d.rounded_rectangle(s(76, 88, 158, 130), radius=9 * SCALE, fill=BLUE)
d.polygon([tuple(s(*p)) for p in [(88, 128), (108, 128), (88, 145)]], fill=BLUE)
d.rounded_rectangle(s(87, 99, 147, 106), radius=3 * SCALE, fill=WHITE)
d.rounded_rectangle(s(87, 112, 131, 119), radius=3 * SCALE, fill=WHITE)
d.rounded_rectangle(s(76, 158, 128, 166), radius=4 * SCALE, fill=BLUE)
d.rounded_rectangle(s(76, 176, 116, 184), radius=4 * SCALE, fill=BLUE)

# The download: the red accent.
d.ellipse(s(134, 144, 218, 228), fill=BLUE)
d.ellipse(s(141, 151, 211, 221), fill=RED)
d.rounded_rectangle(s(171, 166, 181, 190), radius=2 * SCALE, fill=WHITE)
d.polygon([tuple(s(*p)) for p in [(159, 186), (193, 186), (176, 204)]], fill=WHITE)

img.resize((SIZE, SIZE), Image.LANCZOS).save(OUT, optimize=True)
print('Written', OUT)
