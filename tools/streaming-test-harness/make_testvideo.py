"""Write a 2-minute MJPEG AVI test pattern (big clock + frame number) for local playback tests."""
import io, struct, sys
from PIL import Image, ImageDraw, ImageFont
import numpy as np
rng = np.random.default_rng(1)

out = sys.argv[1]
W, H, FPS, SECS = 640, 360, 25, 120
N = FPS * SECS
try:
    font = ImageFont.truetype("C:/Windows/Fonts/arialbd.ttf", 96)
    small = ImageFont.truetype("C:/Windows/Fonts/arial.ttf", 28)
except OSError:
    font = small = ImageFont.load_default()

frames = []
for i in range(N):
    t = i / FPS
    img = Image.new("RGB", (W, H), (20, 30, 60))
    img.paste(Image.fromarray(rng.integers(0, 255, (40, W, 3), dtype=np.uint8)), (0, 14))  # noise strip: keeps bitrate realistic
    d = ImageDraw.Draw(img)
    x = int((i % (FPS * 4)) / (FPS * 4) * (W - 40))
    d.rectangle([x, 300, x + 40, 340], fill=(240, 180, 0))           # moving block
    d.rectangle([0, 0, int(W * i / N), 12], fill=(0, 200, 120))      # progress bar
    d.text((W // 2, 150), f"{int(t // 60):02d}:{int(t % 60):02d}", font=font, fill="white", anchor="mm")
    d.text((W // 2, 245), f"XTREAM LOCAL TEST  frame {i}", font=small, fill=(200, 200, 200), anchor="mm")
    b = io.BytesIO(); img.save(b, "JPEG", quality=70); frames.append(b.getvalue())

def chunk(fourcc, data):
    pad = b"\0" if len(data) % 2 else b""
    return fourcc + struct.pack("<I", len(data)) + data + pad

def lst(kind, data):
    return b"LIST" + struct.pack("<I", len(data) + 4) + kind + data

maxsz = max(len(f) for f in frames)
avih = struct.pack("<IIIIIIIIII4I", 1000000 // FPS, maxsz * FPS, 0, 0x10, N, 0, 1, maxsz, W, H, 0, 0, 0, 0)
strh = struct.pack("<4s4sIHHIIIIIIIIhhhh", b"vids", b"MJPG", 0, 0, 0, 0, 1, FPS, 0, N, maxsz, 0xFFFFFFFF, 0, 0, 0, W, H)
strf = struct.pack("<IiiHH4sIiiII", 40, W, H, 1, 24, b"MJPG", W * H * 3, 0, 0, 0, 0)
hdrl = lst(b"hdrl", chunk(b"avih", avih) + lst(b"strl", chunk(b"strh", strh) + chunk(b"strf", strf)))

movi_body, idx, off = b"", b"", 4
for f in frames:
    c = chunk(b"00dc", f)
    idx += struct.pack("<4sIII", b"00dc", 0x10, off, len(f))
    movi_body += c; off += len(c)
movi = lst(b"movi", movi_body)
body = b"AVI " + hdrl + movi + chunk(b"idx1", idx)
with open(out, "wb") as fh:
    fh.write(b"RIFF" + struct.pack("<I", len(body)) + body)
print("wrote", out, N, "frames")
