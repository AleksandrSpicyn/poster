"""Restore an isolated blank rectangle or a transient local distortion from adjacent frames, keeping all other YUV samples intact."""

import argparse
import hashlib
import json
import os
import tempfile
from collections import deque
from pathlib import Path

import av
import cv2 as cv
import numpy as np

from inspect_performance import digest, open_video


def transient_boxes(a, b, c):
    # Sharp localized excursion followed by a return. Motion and flashes are not evidence for repair.
    changed = (cv.absdiff(a, c) <= 12) & (cv.absdiff(a, b) >= 65) & (cv.absdiff(b, c) >= 65)
    if not 12 <= changed.sum() <= .035*b.size:
        return []
    _, _, components, _ = cv.connectedComponentsWithStats(changed.astype(np.uint8))
    h, w = b.shape
    return [[round(x/w, 5), round(y/h, 5), round((x+dx)/w, 5), round((y+dy)/h, 5)]
            for x, y, dx, dy, size in components[1:]
            if min(dx, dy) >= 3 and size >= 12 and size >= .7*dx*dy and dx*dy <= .015*b.size]


def rectangles(a, b, c):
    h, w = b.shape
    # Demand a filled rectangle, matching neighbors, and a stable border.
    mask = ((b <= 6) | (b >= 249)).astype(np.uint8)
    _, _, regions, _ = cv.connectedComponentsWithStats(mask)
    for x, y, dx, dy, area in regions[1:].tolist():
        if (min(dx, dy) < 6 or area < .98*dx*dy or dx*dy > .015*b.size or any(n % 2 for n in (x, y, dx, dy))
                or min(x, y, w-x-dx, h-y-dy) < 4):
            continue
        inner = np.s_[y:y+dy, x:x+dx]
        if np.std(b[inner]) > 3 or np.mean(cv.absdiff(a[inner], b[inner])) < 65:
            continue
        outer = np.s_[y-4:y+dy+4, x-4:x+dx+4]
        diff = cv.absdiff(a[outer], c[outer])
        border = cv.absdiff(a[outer], b[outer])
        border[4:-4, 4:-4] = 0
        if diff.mean() <= 4 and np.percentile(diff, 95) <= 12 and np.percentile(border, 99) <= 15:
            yield (x, y, dx, dy)


def distortion_seed(a, b, c):
    stable = cv.absdiff(a, c) < 12
    spike = stable & (cv.absdiff(a, b) > 24) & (cv.absdiff(c, b) > 24)
    return spike.astype(np.uint8)


def distortions(a, b, c):
    """Look for a local feature jumping out and back, with a stable surrounding ring."""
    seed = distortion_seed(a, b, c)
    h, w = seed.shape
    radius = max(5, round(min(h, w)*.02))
    mask = cv.dilate(seed, cv.getStructuringElement(cv.MORPH_ELLIPSE, (2*radius+1,)*2))
    _, _, components, _ = cv.connectedComponentsWithStats(mask)
    for x, y, dx, dy, _ in components[1:].tolist():
        x, y = x-x%2, y-y%2
        dx, dy = dx+dx%2+2, dy+dy%2+2
        if min(x, y, w-x-dx, h-y-dy) < 4 or dx*dy > .04*b.size:
            continue
        roi = np.s_[y:y+dy, x:x+dx]
        if seed[roi].sum() < max(40, dx*dy*.025):
            continue
        first, middle, last = a[roi], b[roi], c[roi]
        reference = cv.addWeighted(first, .5, last, .5, 0)
        diff = cv.absdiff(reference, middle)
        border = diff.copy()
        border[4:-4, 4:-4] = 0
        if (np.percentile(border, 99) > 10 or cv.absdiff(first, last).mean() > 3
                or np.percentile(cv.absdiff(first, last), 95) > 10):
            continue
        points = cv.goodFeaturesToTrack(reference, 40, .02, 3)
        if points is None or len(points) < 4:
            continue
        kwargs = {"winSize": (11, 11), "maxLevel": 2}
        moved, valid, _ = cv.calcOpticalFlowPyrLK(reference, middle, points, None, **kwargs)
        back, ok, _ = cv.calcOpticalFlowPyrLK(middle, reference, moved, None, **kwargs)
        good = (valid.ravel() > 0) & (ok.ravel() > 0)
        good &= np.linalg.norm((back-points).reshape(-1, 2), axis=1) < 1.5
        shifts = np.linalg.norm((moved-points).reshape(-1, 2), axis=1)[good]
        if sum(shifts >= max(3, radius*.4)) >= 2 and sum(shifts < 1.5) >= 2:
            yield x, y, dx, dy


def isolated(frames, box):
    x, y, width, height = box
    crops = [image[y:y+height, x:x+width] for image in frames]
    before, enter, leave, after = [cv.absdiff(a, b).mean() for a, b in zip(crops, crops[1:])]
    return min(enter, leave) >= 3*max(1, before, after)


def find_regions(path, deformation=False):
    window = deque(maxlen=5 if deformation else 3)
    with open_video(path) as source:
        video = source.streams.video[0]
        if not video.duration or video.duration*video.time_base > 600 or video.start_time != 0:
            raise ValueError("Expected a short, zero-based source")
        for i, frame in enumerate(source.decode(video=0)):
            scale = min(1, 384/max(frame.width, frame.height))
            gray = frame.reformat(width=round(frame.width*scale), height=round(frame.height*scale),
                                  format="gray").to_ndarray()
            window.append((gray, frame))
            if len(window) < window.maxlen:
                continue
            mid = len(window)//2
            triple = [window[k][0] for k in (mid-1, mid, mid+1)]
            if deformation:
                seed = distortion_seed(*triple)
                if seed.sum() < 5 or cv.boxFilter(seed, cv.CV_32F, (9, 9), normalize=False).max() < 5:
                    continue
            elif not transient_boxes(*triple):
                continue
            images = [v.to_ndarray(format="gray") for _, v in window]
            find = distortions if deformation else rectangles
            for box in find(*images[mid-1:mid+2]):
                if not deformation or isolated(images, box):
                    yield {"frame": i-mid, "time_ms": round(window[mid][1].time*1000), "box_px": box}


def restore(a, b, c, box):
    result = b.copy()
    x, y, w, h = box
    height = b.shape[0]*2//3
    width = b.shape[1]
    size = height*width
    for start, length, stride, factor in ((0, size, width, 1), (size, size//4, width//2, 2),
                                          (size+size//4, size//4, width//2, 2)):
        def plane(pixels):
            channel = pixels.reshape(-1)[start:start+length].reshape(-1, stride)
            return channel[y//factor:(y+h)//factor, x//factor:(x+w)//factor]
        if np.mean(cv.absdiff(plane(a), plane(c))) > 5:
            raise ValueError("Unstable patch")
        plane(result)[:] = cv.addWeighted(plane(a), .5, plane(c), .5, 0)
    return result


def update(signature, frame, pixels):
    signature.update(str((frame.pts * frame.time_base, frame.duration * frame.time_base)).encode())
    signature.update(pixels.tobytes())


def encode(path, preview, defect, edit=None):
    expected = hashlib.sha256()
    with open_video(path) as source, av.open(str(preview), "w", format="mp4") as dest:
        if len(source.streams.video) != 1 or len(source.streams.audio) > 1 or len(source.streams) != 1+len(source.streams.audio):
            raise ValueError("Unsupported tracks")
        video = source.streams.video[0]
        ctx = video.codec_context
        if (ctx.pix_fmt != "yuv420p" or ctx.height % 2 or not video.average_rate
                or video.sample_aspect_ratio not in (None, 1)):
            raise ValueError("Expected square-pixel YUV420p with even height")
        out = dest.add_stream("libx264", rate=video.average_rate, options={"crf": "0", "preset": "veryfast"})
        encoder = out.codec_context
        encoder.width, encoder.height, encoder.pix_fmt = ctx.width, ctx.height, ctx.pix_fmt
        if video.sample_aspect_ratio:
            encoder.sample_aspect_ratio = video.sample_aspect_ratio
        out.time_base = out.codec_context.time_base = video.time_base
        for key in ("color_range", "color_primaries", "color_trc", "colorspace"):
            setattr(out.codec_context, key, getattr(ctx, key))
        if source.streams.audio:
            audio = dest.add_stream_from_template(source.streams.audio[0])
        older = previous = None
        index = 0

        durations = {}

        def mux(packets):
            for packet in packets:
                packet.duration = durations.pop(packet.pts)
                dest.mux(packet)

        def write(frame, pixels):
            if edit is not None:
                pixels = edit(frame, pixels)
            update(expected, frame, pixels)
            image = av.VideoFrame.from_ndarray(pixels, format="yuv420p")
            image.pts, image.time_base = frame.pts, frame.time_base
            durations[frame.pts] = frame.duration
            mux(out.encode(image))

        for packet in source.demux():
            if packet.stream.type == "audio":
                if packet.size:
                    packet.stream = audio
                    dest.mux(packet)
                continue
            for frame in packet.decode():
                if frame.rotation or frame.format.name != "yuv420p":
                    raise ValueError("Unsupported rotation or pixel format")
                pixels = frame.to_ndarray()
                if previous is not None:
                    image, data = previous
                    if defect is not None and index-1 == defect["frame"]:
                        data = restore(older, data, pixels, defect["box_px"])
                    write(image, data)
                    older = data
                previous = (frame, pixels)
                index += 1
        write(*previous)
        mux(out.encode(None))
        if durations:
            raise ValueError("Incomplete video encoding")
    return expected.digest()


def audio_signature(path):
    signature = hashlib.sha256()
    with open_video(path) as source:
        if source.streams.audio:
            for packet in source.demux(audio=0):
                if packet.size:
                    signature.update(str(packet.pts*packet.time_base).encode())
                    signature.update(bytes(packet))
    return signature.digest()


def repair(path, output, deformation=False):
    if output.exists() or output.suffix != ".mp4":
        raise ValueError("Expected an unused MP4 destination")
    original = digest(path)
    candidates = list(find_regions(path, deformation))
    if len(candidates) != 1:
        raise ValueError("Expected one isolated repair candidate")
    defect = candidates[0]
    export(path, output, original, defect, lambda preview: not list(find_regions(preview, deformation)))
    return {"status": "preview", "source_sha256": original, "media_sha256": digest(output), "repair": defect}


def export(path, output, original, defect, verify, edit=None):
    if output.exists() or output.suffix != ".mp4":
        raise ValueError("Expected an unused MP4 destination")
    with tempfile.TemporaryDirectory(dir=output.parent) as tmp:
        preview = Path(tmp) / "preview.mp4"
        expected = encode(path, preview, defect, edit)
        actual = hashlib.sha256()
        with open_video(preview) as source, open_video(path) as original_video:
            stream, reference = source.streams.video[0], original_video.streams.video[0]
            if stream.duration*stream.time_base != reference.duration*reference.time_base:
                raise ValueError("Video duration changed")
            for frame in source.decode(video=0):
                update(actual, frame, frame.to_ndarray())
        if (actual.digest() != expected or audio_signature(path) != audio_signature(preview)
                or not verify(preview) or digest(path) != original):
            raise ValueError("Verification failed")
        os.link(preview, output)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--deformation", action="store_true", help="Check for a one-frame geometric distortion")
    args = parser.parse_args()
    print(json.dumps(repair(args.source, args.output, args.deformation)))
