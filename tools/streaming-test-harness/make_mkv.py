"""Phase 2D closure check 2: build a VALID Matroska test file (V_MJPEG) from the MJPEG AVI test pattern.
Timestamps start at 0, Duration = frames x 40 ms, 1-second clusters (every frame is a keyframe), SeekHead -> Info/Tracks/Cues,
Cues at the end (the common mkvmerge layout). No external tools.
Usage: make_mkv.py <source.avi> <out.mkv>
"""
import struct, sys

SRC, DST = sys.argv[1], sys.argv[2]


def read_avi_frames(path):
    d = open(path, "rb").read()
    hdr = d.find(b"avih")
    usec, = struct.unpack("<I", d[hdr + 8:hdr + 12])
    w, h = struct.unpack("<II", d[hdr + 40:hdr + 48])
    movi = d.find(b"LIST", 12)
    while d[movi + 8:movi + 12] != b"movi":
        movi = d.find(b"LIST", movi + 4)
    end = movi + 8 + struct.unpack("<I", d[movi + 4:movi + 8])[0]
    p, frames = movi + 12, []
    while p + 8 <= end:
        cid, size = d[p:p + 4], struct.unpack("<I", d[p + 4:p + 8])[0]
        if cid[2:] in (b"dc", b"db"):
            frames.append(d[p + 8:p + 8 + size])
        p += 8 + size + (size & 1)
    return frames, usec, w, h


def vid(i):            # element id bytes
    return i.to_bytes((i.bit_length() + 7) // 8, "big")


def size8(n):          # 8-byte EBML size
    return bytes([0x01]) + n.to_bytes(7, "big")


def el(i, payload):
    return vid(i) + size8(len(payload)) + payload


def uint(i, v, n=None):
    n = n or max(1, (v.bit_length() + 7) // 8)
    return el(i, v.to_bytes(n, "big"))


def flt(i, v):
    return el(i, struct.pack(">d", v))


def s(i, v):
    return el(i, v.encode())


frames, usec, W, H = read_avi_frames(SRC)
ms = usec // 1000
n = len(frames)
ebml = el(0x1A45DFA3, uint(0x4286, 1) + uint(0x42F7, 1) + uint(0x42F2, 4) + uint(0x42F3, 8) + s(0x4282, "matroska")
          + uint(0x4287, 4) + uint(0x4285, 2))
info = el(0x1549A966, uint(0x2AD7B1, 1_000_000) + flt(0x4489, float(n * ms)) + s(0x4D80, "p2d make_mkv.py") + s(0x5741, "p2d make_mkv.py"))
tracks = el(0x1654AE6B, el(0xAE, uint(0xD7, 1) + uint(0x73C5, 1) + uint(0x83, 1) + uint(0x9C, 0) + s(0x86, "V_MJPEG")
                           + uint(0x23E383, usec * 1000) + el(0xE0, uint(0xB0, W) + uint(0xBA, H))))


def seekhead(pos_info, pos_tracks, pos_cues):
    def seek(target_id, pos):
        return el(0x4DBB, el(0x53AB, vid(target_id)) + uint(0x53AC, pos, 8))
    return el(0x114D9B74, seek(0x1549A966, pos_info) + seek(0x1654AE6B, pos_tracks) + seek(0x1C53BB6B, pos_cues))


sh_len = len(seekhead(0, 0, 0))
pos = sh_len
pos_info = pos; pos += len(info)
pos_tracks = pos; pos += len(tracks)
clusters, cues = [], []
per_cluster = max(1, 1000 // ms)
for c0 in range(0, n, per_cluster):
    t_cluster = c0 * ms
    body = uint(0xE7, t_cluster)
    for i in range(c0, min(n, c0 + per_cluster)):
        rel = i * ms - t_cluster
        body += el(0xA3, bytes([0x81]) + struct.pack(">h", rel) + bytes([0x80]) + frames[i])
    cl = el(0x1F43B675, body)
    cues.append((t_cluster, pos))
    clusters.append(cl); pos += len(cl)
pos_cues = pos
cue_el = el(0x1C53BB6B, b"".join(el(0xBB, uint(0xB3, t) + el(0xB7, uint(0xF7, 1) + uint(0xF1, p))) for t, p in cues))
segment_body = seekhead(pos_info, pos_tracks, pos_cues) + info + tracks + b"".join(clusters) + cue_el
assert len(seekhead(pos_info, pos_tracks, pos_cues)) == sh_len
with open(DST, "wb") as f:
    f.write(ebml + vid(0x18538067) + size8(len(segment_body)) + segment_body)
print({"frames": n, "frame_ms": ms, "size": W * 0 + len(ebml) + 12 + len(segment_body), "duration_s": n * ms / 1000,
       "clusters": len(clusters), "cues": len(cues), "width": W, "height": H})
