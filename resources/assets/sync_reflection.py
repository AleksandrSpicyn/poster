"""Find a face in a narrow reflective surface and transfer visible lip motion from the same frames."""

import argparse
import json
import math
from dataclasses import dataclass
from pathlib import Path

import cv2 as cv
import numpy as np

from inspect_motion import detector
from inspect_performance import delivery, digest, open_video, soundtrack
from repair_reflection import planes
from repair_region import export


@dataclass(frozen=True)
class Mouth:
    x: float
    y: float
    width: float
    angle: float
    yaw: float
    opening: float


def detect_faces(frame, engine):
    import mediapipe as mp

    pixels = frame.to_ndarray(format="rgb24")
    h, w = pixels.shape[:2]
    if min(w, h) < 96:
        raise ValueError("Picture too small for face pairing")
    detections = []
    for fraction in (1, .6, .55, .5, .45, .4, .375, .35):
        side = round(min(w, h)*fraction)
        for y in range(0, h-side+1, side//3):
            for x in sorted({0, (w-side)//2, w-side}):
                crop = np.ascontiguousarray(pixels[y:y+side, x:x+side])
                image = mp.Image(image_format=mp.ImageFormat.SRGB, data=crop)
                for face in engine.detect(image).face_landmarks:
                    def point(i):
                        return np.array([x+side*face[i].x, y+side*face[i].y])
                    left, right = point(61), point(291)
                    center = (left+right)/2
                    width = float(np.linalg.norm(right-left))
                    if width < 24 or width > side*.34 or right[0] <= left[0]:
                        continue
                    eye = (point(33)+point(263))/2
                    yaw = (point(1)[0]-eye[0])/width
                    angle = math.atan2(*(right-left)[::-1])
                    opening = np.linalg.norm(point(13)-point(14))/width
                    if abs(angle) < .7 and center[1]-eye[1] > width*.6 and abs(yaw) > .12:
                        detections.append(Mouth(*center, width, angle, yaw, opening))
    return detections


def clusters(faces):
    groups = []
    for face in sorted(faces, key=lambda f: -f.width):
        for group in groups:
            first = group[0]
            if math.hypot(first.x-face.x, first.y-face.y) < first.width*.34:
                group.append(face)
                break
        else:
            groups.append([face])
    return [Mouth(*np.median([list(vars(f).values()) for f in group], axis=0))
            for group in groups if len(group) >= 2]


def framed(gray, face):
    # Opposite long edges must straddle the projected mouth, not just pass nearby.
    length = round(face.width*2)
    lines = cv.HoughLinesP(cv.Canny(gray, 45, 100), 1, np.pi/180, max(24, round(length*.6)),
                           minLineLength=length, maxLineGap=round(face.width*.3))
    if lines is None:
        return False
    sides = []
    for x, y, right, bottom in lines.reshape(-1, 4).tolist():
        dx, dy = right-x, bottom-y
        a, b = face.x-x, face.y-y
        distance = (dx*b-dy*a)/math.hypot(dx, dy)
        if .35*face.width < abs(distance) < 1.5*face.width and 0 < a*dx+b*dy < dx*dx+dy*dy:
            sides.append((math.atan2(dy, dx), distance))
    return any(abs(first-second) < .22 and a*b < 0 for first, a in sides for second, b in sides)


def identify(gray, faces):
    candidates = []
    for small in faces:
        if small.opening > .12 or not framed(gray, small):
            continue
        for large in faces:
            if (large.yaw*small.yaw > 0 and .48 < small.width/large.width < .93
                    and abs(large.angle-small.angle) < .42 and large.opening < .12
                    and math.hypot(large.x-small.x, large.y-small.y) > 1.5*large.width):
                candidates.append((large, small))
    if len(candidates) != 1:
        raise ValueError("No unique face and reflection. Choose a neutral frame before speech")
    pair = candidates[0]
    patches = [strip(gray, (m.x, m.y), m.width) for m in pair]
    if min(p.std() for p in patches) < 5 or np.corrcoef(*(p.ravel() for p in patches))[0, 1] < .3:
        raise ValueError("Insufficient similarity between neutral mouths")
    return pair


def follow(previous, current, position, width):
    # Track the area above the lips. The lips themselves deform during speech.
    points = np.float32([(x, y) for x in np.linspace(-.58, .38, 10)
                         for y in np.linspace(-1.15, -.36, 9)])*float(width) + np.float32(position)
    options = {"winSize": (13, 13), "maxLevel": 2}
    moved, valid, error = cv.calcOpticalFlowPyrLK(previous, current, points, None, **options)
    back, ok, _ = cv.calcOpticalFlowPyrLK(current, previous, moved, None, **options)
    good = (error.ravel() < 10) & (valid.ravel() > 0) & (ok.ravel() > 0)
    good &= np.linalg.norm(back-points, axis=1) < 1.5
    if good.mean() < .6:
        raise ValueError("Insufficient stable face points")
    delta = np.median((moved-points)[good], axis=0)
    if np.linalg.norm(delta) > width*.2:
        raise ValueError("Tracking jump")
    return position + delta


def transfer(pixels, pair, centers, strength):
    source, target = pair
    (sx, sy), (tx, ty) = centers
    result = pixels.copy()
    scale = source.width/target.width
    angle = source.angle-target.angle
    co, si = math.cos(angle), math.sin(angle)
    for index, (original, output) in enumerate(zip(planes(pixels), planes(result), strict=True)):
        factor = 1 if index == 0 else 2
        size = target.width/factor
        left, top = round(tx/factor-size), round(ty/factor-size*.72)
        right, bottom = round(tx/factor+size), round(ty/factor+size*.72)
        if min(left, top, len(original)-bottom, original.shape[1]-right) < 0:
            raise ValueError("Reflection outside picture")
        y, x = np.mgrid[top:bottom, left:right].astype(np.float32)
        x -= tx/factor
        y -= ty/factor
        u = (x*co-y*si)*scale*.86 + (sx-.085*source.width*np.sign(source.yaw))/factor
        v = (x*si+y*co)*scale + sy/factor
        donor = cv.remap(original, np.float32(u), np.float32(v), cv.INTER_LINEAR).astype(np.float32)
        region = output[top:bottom, left:right]
        radius = np.hypot(x/(.87*size), y/(.6*size))
        # Keep the far cheek edge and the background outside the reflected lips.
        profile = (u-sx/factor) * np.sign(source.yaw) / (source.width/factor)
        ring = (radius > .72) & (radius < 1) & (profile < .42)
        shift = np.clip(np.median(region[ring].astype(np.float32)-donor[ring]), -40, 40)
        corrected = np.clip(donor+shift, 0, 255)
        alpha = np.clip((1-radius)*2.8, 0, 1)*np.clip((.535-profile)/.14, 0, 1)*strength
        region[:] = np.rint(region*(1-alpha)+corrected*alpha)
    return result


def strip(gray, position, width):
    size = (round(width*1.2), round(width*.65))
    crop = cv.getRectSubPix(gray, size, tuple(map(float, position)))
    return cv.resize(crop, (48, 24), interpolation=cv.INTER_AREA).astype(np.float32)


def motion_score(first, second):
    def trace(series):
        return np.mean(np.abs(np.diff(np.stack(series), axis=0)), axis=(1, 2))
    a, b = trace(first), trace(second)
    if len(a) < 8 or a.std() < .5:
        raise ValueError("Insufficient voice motion")
    return float(np.corrcoef(a, b)[0, 1]) if b.std() > .01 else 0.


def sync(source, output, engine, start, end):
    if start < 0 or not 600 <= end-start <= 5000:
        raise ValueError("Select a short response starting on a neutral frame")
    if output.exists() or output.suffix != ".mp4":
        raise ValueError("Expected an unused MP4 destination")
    original = digest(source)
    with open_video(source) as video:
        stream = video.streams.video[0]
        if stream.start_time != 0 or not stream.duration or stream.duration * stream.time_base > 600:
            raise ValueError("Expected a short zero-based take")
        for frame in video.decode(video=0):
            if frame.time*1000 >= start:
                break
        else:
            raise ValueError("Interval outside video")
        anchor = frame.to_ndarray(format="gray")
        pair = identify(anchor, clusters(detect_faces(frame, engine)))
    positions = [np.array([face.x, face.y]) for face in pair]
    history, measures = {}, {}
    previous = None
    last = None

    def edit(frame, pixels):
        nonlocal previous, positions, last
        ms = round(frame.time*1000)
        if not start <= ms < end:
            return pixels
        gray = pixels[:frame.height]
        if previous is not None:
            if ms-last > 100 or cv.absdiff(previous, gray).mean() > 28:
                raise ValueError("Discontinuity inside response")
            positions = [follow(previous, gray, pos, face.width) for pos, face in zip(positions, pair)]
        for face, position in zip(pair, positions):
            if min(*position, gray.shape[1]-position[0], gray.shape[0]-position[1]) < 1.25*face.width:
                raise ValueError("Face at picture edge")
            if np.linalg.norm(position-[face.x, face.y]) > face.width*.6:
                raise ValueError("Unsupported displacement")
        history[ms] = positions
        last, previous = ms, gray.copy()
        return transfer(pixels, pair, positions, min(1, (ms-start)/100, (end-ms)/100))

    def verify(preview):
        if not history or min(history)-start > 100 or end-max(history) > 100:
            return False
        reference, before, after = [], [], []
        for path, series in ((source, before), (preview, after)):
            with open_video(path) as stream:
                for frame in stream.decode(video=0):
                    ms = round(frame.time*1000)
                    if ms not in history or min(ms-start, end-ms) < 100:
                        continue
                    gray = frame.to_ndarray(format="gray")
                    if path == source:
                        reference.append(strip(gray, history[ms][0], pair[0].width))
                    series.append(strip(gray, history[ms][1], pair[1].width))
        prior, updated = motion_score(reference, before), motion_score(reference, after)
        measures.update(before=prior, after=updated)
        return updated > .7 and updated-prior > .2

    export(source, output, original, None, verify, edit)
    return {"status": "preview", "source_sha256": original, "media_sha256": digest(output),
            "start_ms": start, "end_ms": end, "frames": len(history), "mouths": [vars(m) for m in pair], "motion_correlation": measures}


def response_window(segments, duration_ms):
    if not segments:
        raise ValueError("No speech detected")
    # Allow for lip movement leading the voice and a short settling interval.
    start = max(0, round(segments[-1]["start_ms"]/100)*100-600)
    if len(segments) > 1:
        start = max(start, segments[-2]["end_ms"]+50)
    end = min(duration_ms, round(segments[-1]["end_ms"]/100)*100+200)
    if start >= segments[-1]["start_ms"] or end < segments[-1]["end_ms"]:
        raise ValueError("No neutral interval around the response")
    return start, end


def last_response(path):
    with open_video(path) as source:
        video = source.streams.video[0]
        if video.start_time != 0 or not video.duration or video.duration*video.time_base > 600:
            raise ValueError("Expected a short zero-based take")
        duration = round(video.duration*video.time_base*1000)
    return response_window(delivery(soundtrack(path, 0))["segments"], duration)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--model", type=Path, required=True)
    parser.add_argument("--start-ms", type=int)
    parser.add_argument("--end-ms", type=int)
    parser.add_argument("--last-response", action="store_true", help="Use the last isolated VAD segment")
    args = parser.parse_args()
    if args.last_response:
        if args.start_ms is not None or args.end_ms is not None:
            parser.error("Choose either --last-response or explicit times")
        args.start_ms, args.end_ms = last_response(args.source)
    elif args.start_ms is None or args.end_ms is None:
        parser.error("Supply --last-response or both --start-ms and --end-ms")
    with detector(args.model) as engine:
        print(json.dumps(sync(args.source, args.output, engine, args.start_ms, args.end_ms)))
