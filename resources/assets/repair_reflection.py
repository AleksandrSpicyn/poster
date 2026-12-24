"""Stabilize a false reflection during a still reaction using a clean frame from the same shot."""

import argparse
import json
from pathlib import Path

import cv2 as cv
import numpy as np

from inspect_continuity import MotionPair, ObjectTrack, change
from inspect_performance import digest, open_video
from repair_region import export


def box_pixels(box, width, height):
    x, y, right, bottom = box
    if not (0 <= x < right <= 1 and 0 <= y < bottom <= 1):
        raise ValueError("Invalid region")
    return tuple(round(n*d) for n, d in zip(box, (width, height, width, height)))


def planes(data):
    h, w = data.shape[0]*2//3, data.shape[1]
    yield data[:h]
    for channel in np.split(data[h:].reshape(-1), 2):
        yield channel.reshape(h//2, w//2)


def locate(gray, template, ring, bounds, pad):
    x, y, right, bottom = bounds
    left, top = max(0, x-pad), max(0, y-pad)
    scores = cv.matchTemplate(gray[top:bottom+pad, left:right+pad], template, cv.TM_CCOEFF_NORMED, mask=ring)
    scores[~np.isfinite(scores)] = -1
    _, peak, _, (u, v) = cv.minMaxLoc(scores)
    if peak < .7:
        raise ValueError("Lost reflection boundary")
    return left+u-x, top+v-y


def apply_patch(pixels, donor, box, offset, strength):
    result = pixels.copy()
    dx, dy = offset
    for i, (dest, src) in enumerate(zip(planes(result), planes(donor), strict=True)):
        scale = 1 if i == 0 else 2
        x, y, right, bottom = [round(n/scale) for n in box]
        w, h = right-x, bottom-y
        px, py = x+round(dx/scale), y+round(dy/scale)
        if px < 0 or py < 0 or py+h > len(dest) or px+w > dest.shape[1]:
            raise ValueError("Reflection left the frame")
        target = dest[py:py+h, px:px+w]
        patch = src[y:bottom, x:right]
        v, u = np.ogrid[-1:1:complex(h), -1:1:complex(w)]
        alpha = np.clip((1-np.hypot(u, v))*4, 0, 1)*strength
        target[:] = np.rint(target*(1-alpha) + patch*alpha)
    return result


def repair(path, output, plan):
    original = digest(path)
    start, end = plan["start_ms"], plan["end_ms"]
    if original != plan["media_sha256"] or start < 0 or not 500 <= end-start <= 4000:
        raise ValueError("Expected matching source and a short reaction")
    with open_video(path) as source:
        for frame in source.decode(video=0):
            if frame.time*1000 >= end:
                break
        else:
            raise ValueError("Missing clean end frame")
        if frame.time*1000-end > 100 or frame.format.name != "yuv420p":
            raise ValueError("Unsupported reference")
        w, h = frame.width, frame.height
        donor = frame.to_ndarray()
    x, y, right, bottom = box = box_pixels(plan["reflection"], w, h)
    a, b, c, d = box_pixels(plan["source"], w, h)
    if not (right <= a or bottom <= b or c <= x or d <= y):
        raise ValueError("Source overlaps reflection")
    if min(right-x, bottom-y, c-a, d-b) < 12 or (right-x)*(bottom-y) > .04*w*h:
        raise ValueError("Unreliable patch size")
    border = round(max(right-x, bottom-y)*.32)
    bounds = (max(0, x-border), max(0, y-border), min(w, right+border), min(h, bottom+border))
    l, t, r, s = bounds
    template = donor[t:s, l:r]
    ring = np.ones_like(template)
    ring[y-t:bottom-t, x-l:right-l] = 0
    if template[ring > 0].std() < 10:
        raise ValueError("No trackable border")
    # The reflected subject can move independently of the outer surface.
    anchor = (x+(right-x)//6, y-(bottom-y)//4, x+(right-x)*4//7, y+(bottom-y)//5)
    ax, ay, ar, ab = anchor
    if ay < 0:
        raise ValueError("Missing inner landmark")
    landmark = donor[ay:ab, ax:ar]
    positions, activity, source_motion, mismatches = {}, [], [], []
    last, prev, thumbnail = None, None, None

    def edit(frame, pixels):
        nonlocal last, prev, thumbnail
        ms = round(frame.time*1000)
        if not start <= ms < end:
            return pixels
        gray = pixels[:h]
        small = cv.resize(gray, (96, 96), interpolation=cv.INTER_AREA)
        if thumbnail is not None and cv.absdiff(thumbnail, small).mean() > 28:
            raise ValueError("Shot changed during reflection repair")
        thumbnail = small
        surface = locate(gray, template, ring, bounds, border*2)
        offset = locate(gray, landmark, np.ones_like(landmark), anchor, border*2)
        if np.linalg.norm(np.subtract(surface, offset)) > border*.65:
            raise ValueError("Ambiguous inner landmark")
        if positions and np.linalg.norm(np.subtract(offset, positions[last])) > border*.4:
            raise ValueError("Tracking jump")
        positions[ms] = offset
        if last is not None and ms-last > 100:
            raise ValueError("Missing frames")
        last = ms
        if prev is None or ms-prev[0] >= 180:
            if prev is not None:
                value = change(prev[1], gray, plan["source"])
                if value is None or value > .12:
                    raise ValueError("Source is moving or occluded")
                source_motion.append(value)
            prev = (ms, gray.copy())
        ramp = min(1, (ms-start)/120, (end-ms)/120)
        return apply_patch(pixels, donor, box, offset, ramp)

    def verify(preview):
        if (not positions or min(positions)-start > 100 or end-max(positions) > 100 or len(source_motion) < 2
                or np.linalg.norm(positions[last]) > border*.4):
            return False
        for video in (path, preview):
            traces = []
            regions = [ObjectTrack({"name": name, "frame_ms": start, "box": plan[name]})
                       for name in ("source", "reflection")]
            pair = MotionPair(*regions)
            with open_video(video) as stream:
                for frame in stream.decode(video=0):
                    ms = round(frame.time*1000)
                    if ms not in positions:
                        continue
                    gray = frame.to_ndarray(format="gray")
                    for obj in regions:
                        obj.observe(gray, ms, False)
                    pair.observe(frame, ms)
                    if min(ms-start, end-ms) < 120:
                        continue
                    dx, dy = positions[ms]
                    traces.append(gray[y+dy:bottom+dy, x+dx:right+dx].copy())
            mismatches.append([e for e in pair.events if e["more_motion"] == "reflection"])
            if len(traces) < 3:
                return False
            activity.append(float(np.mean(np.std(traces, axis=0))))
        return bool(mismatches[0]) and not mismatches[1] and activity[0] >= 5 and activity[1] < activity[0]*.65

    export(path, output, original, None, verify, edit)
    return {"status": "preview", "source_sha256": original, "media_sha256": digest(output),
            "frames": len(positions), "mismatches_before_after": mismatches,
            "motion_before_after": activity, "max_source_change": max(source_motion)}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("source", "plan", "output"):
        parser.add_argument(name, type=Path)
    args = parser.parse_args()
    print(json.dumps(repair(args.source, args.output, json.loads(args.plan.read_text()))))
