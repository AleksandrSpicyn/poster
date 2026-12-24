"""Join local appearance and speech evidence and flag interrupted visual tracks."""

import argparse
import json
import math
from collections import Counter
from pathlib import Path

import cv2 as cv
import numpy as np

from inspect_motion import assess, detector, mouths, track_samples
from repair_region import find_regions, rectangles, transient_boxes
from inspect_performance import MODEL_SHA256, digest, local, open_video


def face_vote(faces, target, sample, refs, width, height):
    matches = []
    for name, hit in sample["matches"].items():
        ref = refs[hit["reference"]]
        if ref["kind"] != "face" or ref["character"] != name or hit["status"] != "candidate":
            continue
        x, y = hit["center"]
        # A matching face patch can cover the eyes or forehead as well as the cheeks.
        distances = sorted((math.hypot(x*width-px, max(0, py-.5*size-y*height, y*height-py+.19*size))/size, track)
                           for track, (px, py, size) in faces.items())
        if not distances or distances[0][1] != target or distances[0][0] > .8:
            continue
        if len(distances) > 1 and distances[1][0] - distances[0][0] < .15:
            continue
        matches.append(name)
    return matches[0] if len(matches) == 1 else None


def speakers(row, samples, cuts, width, height):
    segments = row["delivery"]["segments"]
    lines, _ = assess(samples, cuts, segments)
    tracks = track_samples(samples, cuts)
    for line, segment in zip(lines, segments):
        line.update(character=None, evidence_ms=[])
        if not segment.get("word_count"):
            line["status"] = "unconfirmed_speech"
            continue
        if len(line["moving_tracks"]) != 1:
            continue
        target = line["moving_tracks"][0]
        votes = {}
        for sample in row["samples"]:
            ms = sample["frame_ms"]
            if not line["start_ms"] <= ms < line["end_ms"]:
                continue
            faces = {}
            for index, track in enumerate(tracks):
                t, x, y, size, _ = min(track, key=lambda item: abs(item[0]-ms))
                if abs(ms-t) <= 100 and not any(min(ms, t) < cut <= max(ms, t) for cut in cuts):
                    faces[index] = (x, y, size)
            name = face_vote(faces, target, sample, row["references"], width, height)
            if name:
                votes[ms] = name
        line["evidence_ms"] = sorted(votes)
        line["status"] = "uncertain_identity"
        if len(votes) >= 2 and len(set(votes.values())) == 1 and max(votes)-min(votes) >= 250:
            line.update(character=next(iter(votes.values())), status="visual_speaker_candidate")
    return lines


def missing_regions(previous, current):
    points = cv.goodFeaturesToTrack(previous, 400, .015, 4)
    if points is None or len(points) < 24:
        return []
    moved, valid, errors = cv.calcOpticalFlowPyrLK(previous, current, points, None, maxLevel=2)
    back, returned, _ = cv.calcOpticalFlowPyrLK(current, previous, moved, None, maxLevel=2)
    good = (valid.ravel() > 0) & (returned.ravel() > 0) & (errors.ravel() < 20)
    good &= np.linalg.norm((back-points).reshape(-1, 2), axis=1) <= 1.5
    if good.mean() < .72:
        return []
    # Only flag clustered losses against a stable surrounding shot.
    h, w = previous.shape
    cells = (points.reshape(-1, 2) * [6/w, 6/h]).astype(int)
    counts = Counter(map(tuple, cells))
    lost = Counter(map(tuple, cells[~good]))
    return [{"box": [round(int(x)/6, 4), round(int(y)/6, 4), round((int(x)+1)/6, 4), round((int(y)+1)/6, 4)],
             "lost": n, "tracked": counts[x, y]} for (x, y), n in lost.items()
            if n >= 5 and n >= counts[x, y]*.8]


class ObjectTrack:
    """Follow a supplied reference patch within one shot, without adapting to occluders."""

    def __init__(self, item):
        self.name = item["name"]
        self.mirrors = item.get("mirrors")
        self.start = item["frame_ms"]
        self.box = item["box"]
        x, y, right, bottom = self.box
        if not self.name or self.start < 0 or not (0 <= x < right <= 1 and 0 <= y < bottom <= 1):
            raise ValueError("Invalid object anchor")
        self.template = None
        self.finished = False
        self.events = []
        self.misses = 0
        self.last = None

    def observe(self, gray, ms, cut):
        if self.finished or ms < self.start:
            return
        h, w = gray.shape
        if self.template is None:
            x, y, right, bottom = [round(n*d) for n, d in zip(self.box, (w, h, w, h))]
            self.template = gray[y:bottom, x:right].copy()
            if min(self.template.shape) < 10 or self.template.std() < 10:
                raise ValueError("Object patch too small or flat")
            self.position = x, y
            self.events.append({"status": "anchor", "time_ms": ms})
            self.last = ms
            return
        if cut:
            self.finished = True
            self.events.append({"status": "shot_ended", "time_ms": ms})
            return
        if ms-self.last < 90:
            return
        self.last = ms
        x, y = self.position
        dy, dx = self.template.shape
        pad = max(16, round(.6*max(dx, dy)))
        left, top = max(0, x-pad), max(0, y-pad)
        roi = gray[top:y+dy+pad, left:x+dx+pad]
        scores = cv.matchTemplate(roi, self.template, cv.TM_CCOEFF_NORMED)
        _, score, _, (u, v) = cv.minMaxLoc(scores)
        scores[max(0, v-dy//2):v+dy//2+1, max(0, u-dx//2):u+dx//2+1] = -1
        if score < .65 or score-scores.max() < .06:
            self.misses += 1
            if self.misses == 1:
                self.first_miss = ms
            if self.misses == 2:
                self.events.append({"status": "lost_or_occluded", "time_ms": self.first_miss})
            return
        self.position = left+u, top+v
        if self.misses >= 2:
            self.events.append({"status": "reacquired", "time_ms": ms})
        self.misses = 0

    def summary(self):
        return {"name": self.name, "events": self.events, "last_sample_ms": self.last,
                "status": "not_seen" if self.last is None else "sampled"}


def change(previous, current, box):
    h, w = previous.shape
    x, y, right, bottom = [round(n*d) for n, d in zip(box, (w, h, w, h))]
    patch = previous[y:bottom, x:right]
    if patch.std() < 8:
        return None
    pad = round(max(patch.shape)*.25)
    search = current[max(y-pad, 0):bottom+pad, max(x-pad, 0):right+pad]
    return 1-float(cv.matchTemplate(search, patch, cv.TM_CCOEFF_NORMED).max())


class MotionPair:
    """Compare two fixed camera regions within the same shot, allowing small translations."""

    def __init__(self, source, reflection):
        self.source, self.reflection = source, reflection
        self.last = None
        self.events = []
        self.direction = None
        self.count = 0

    def observe(self, frame, ms):
        if any(obj.finished or obj.template is None for obj in (self.source, self.reflection)):
            return
        if self.last is not None and ms-self.last < 180:
            return
        current = frame.to_ndarray(format="gray")
        if self.last is not None:
            a, b = [change(self.previous, current, obj.box) for obj in (self.source, self.reflection)]
            self.compare(ms, a, b)
        self.previous, self.last = current, ms

    def compare(self, ms, a, b):
        if a is None or b is None or max(a, b) < .1 or min(a, b) > .04:
            self.count = 0
            return
        direction = self.source.name if a > b else self.reflection.name
        if self.direction != direction or not self.count:
            self.count = 0
            self.start = self.last
        self.count += 1
        self.direction = direction
        if self.count == 2:
            self.events.append({"from_ms": self.start, "to_ms": ms, "more_motion": direction,
                                "pair": [self.source.name, self.reflection.name]})
        elif self.count > 2:
            self.events[-1]["to_ms"] = ms


def suggestions(first, current, ms, limit=5):
    """Rank distinct, trackable patches by detail and change within one shot."""
    h, w = current.shape
    radius = max(8, round(min(h, w)*.081))
    if min(h, w) <= radius*2:
        return []
    detail = cv.cornerMinEigenVal(current, 5)
    delta = cv.absdiff(first, current).astype(np.float32)
    weight = cv.blur(detail, (radius, radius)) * (1+cv.blur(delta, (radius, radius))/8)
    weight[:radius] = weight[-radius:] = 0
    weight[:, :radius] = weight[:, -radius:] = 0
    regions = []
    for _ in range(limit*3):
        _, peak, _, (x, y) = cv.minMaxLoc(weight)
        if peak < .0002 or len(regions) >= limit:
            break
        cv.circle(weight, (x, y), radius*2, 0, -1)
        patch = current[y-radius:y+radius, x-radius:x+radius]
        if patch.std() < 12:
            continue
        search = first[max(0, y-radius*2):y+radius*2, max(0, x-radius*2):x+radius*2]
        correlation = cv.matchTemplate(search, patch, cv.TM_CCOEFF_NORMED)
        if correlation.max() < .7:
            continue
        regions.append({"name": f"patch-{ms}-{len(regions)}", "frame_ms": ms,
                        "box": [(x-radius)/w, (y-radius)/h, (x+radius)/w, (y+radius)/h]})
    return regions


def profile_samples(engine, frame):
    import av

    rgb = frame.to_ndarray(format="rgb24")
    h, w = rgb.shape[:2]
    side = round(.73*min(h, w))
    top = min(h-side, round(.32*min(h, w)))
    faces = []
    for left in (0, w-side):
        crop = av.VideoFrame.from_ndarray(rgb[top:top+side, left:left+side], format="rgb24")
        for x, y, size, gap in mouths(engine, crop):
            x, y = x+left, y+top
            if not any(math.hypot(x-px, y-py) < .35*max(scale, size) for px, py, scale, _ in faces):
                faces.append((x, y, size, gap))
    return faces


def reconcile(primary, tiled):
    for line, extra in zip(primary, tiled, strict=True):
        if extra["character"] is None:
            continue
        if line["character"] and line["character"] != extra["character"]:
            line.update(status="conflicting_views", character=None, evidence_ms=[])
        elif not line["character"] and line["status"] != "multiple_moving_mouths":
            line.update(extra, view="overlapping_crops")
    return primary


def inspect(path, row, engine, objects=()):
    samples, cuts, losses, defects = [], [], [], []
    older = previous = anchor = None
    first = middle = None
    repairs = []
    last_face = -1000
    auto, active, tiled = [], [], []
    scan = True
    named = {obj.name: obj for obj in objects}
    if len(named) != len(objects) or any(obj.mirrors == obj.name for obj in objects):
        raise ValueError("Expected distinct object names")
    pairs = [MotionPair(named[obj.mirrors], obj) for obj in objects if obj.mirrors]
    spans = row["delivery"]["segments"]
    with open_video(path) as source:
        stream = source.streams.video[0]
        if stream.start_time != 0 or not stream.duration or stream.duration*stream.time_base > 600:
            raise ValueError("Expected short zero-based video")
        width, height = stream.codec_context.width, stream.codec_context.height
        scale = min(1, 384/max(width, height))
        for index, frame in enumerate(source.decode(video=0)):
            ms = round(frame.time*1000)
            gray = frame.reformat(width=round(width*scale), height=round(height*scale),
                                  format="gray").to_ndarray()
            if previous is not None and cv.absdiff(previous, gray).mean() > 28:
                cuts.append(ms)
                older = anchor = None
                scan = True
            for obj in active:
                obj.observe(gray, ms, bool(cuts and ms == cuts[-1]))
            active = [obj for obj in active if not obj.finished]
            for obj in objects:
                obj.observe(gray, ms, bool(cuts and ms == cuts[-1]))
            for pair in pairs:
                pair.observe(frame, ms)
            if older is not None:
                boxes = transient_boxes(older, previous, gray)
                if boxes:
                    triple = [v.to_ndarray(format="gray") for v in (first, middle, frame)]
                    for box in rectangles(*triple):
                        repairs.append({"frame": index-1, "time_ms": last_ms, "box_px": box})
                    defects.append({"frame": index-1, "time_ms": last_ms, "boxes": boxes})
            if anchor is None or ms-anchor_ms >= 200:
                if anchor is not None:
                    if scan:
                        for item in suggestions(anchor, gray, ms):
                            obj = ObjectTrack(item)
                            obj.observe(gray, ms, False)
                            active.append(obj)
                            auto.append(obj)
                        scan = False
                    for region in missing_regions(anchor, gray):
                        losses.append({"from_ms": anchor_ms, "to_ms": ms, **region})
                anchor, anchor_ms = gray, ms
            if ms-last_face >= 100 and any(s["start_ms"]-150 <= ms <= s["end_ms"]+150 for s in spans):
                samples.append((ms, mouths(engine, frame)))
                if any(s.get("word_count") and s["start_ms"]-150 <= ms <= s["end_ms"]+150 for s in spans):
                    tiled.append((ms, profile_samples(engine, frame)))
                last_face = ms
            older, previous, last_ms = previous, gray, ms
            first, middle = middle, frame
    speech = speakers(row, samples, cuts, width, height)
    if tiled:
        reconcile(speech, speakers(row, tiled, cuts, width, height))
    return {"speech": speech, "cuts_ms": cuts,
            "auto_regions": [dict(obj.summary(), box=obj.box, frame_ms=obj.start) for obj in auto],
            "motion_mismatches": [event for pair in pairs for event in pair.events],
            "objects": [obj.summary() for obj in objects], "local_track_losses": losses, "transients": defects, "blank_rectangles": repairs}


def validated(root, profiles, row):
    profile = profiles[row["series"]]
    base = (root / profile.get("root", ".")).resolve(strict=True)
    scope = (base / profile.get("video_folder", ".")).resolve(strict=True)
    if not base.is_relative_to(root) or not scope.is_relative_to(base) or row["references"] != profile["references"]:
        raise ValueError("Foreign profile")
    path = local(base, row["file"])
    if not path.is_relative_to(scope) or row["model_sha256"] != MODEL_SHA256 or digest(path) != row["media_sha256"]:
        raise ValueError("Foreign or stale appearance report")
    for reference in profile["references"]:
        if digest(local(base, reference["image"])) != reference["sha256"]:
            raise ValueError("Changed reference")
    return path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("performance", type=Path)
    for name in ("root", "cast", "model"):
        parser.add_argument("--"+name, type=Path, required=True)
    parser.add_argument("--objects", type=Path, help="Optional private JSON array of shot anchors")
    parser.add_argument("--scan-deformations", action="store_true", help="Also inspect isolated local geometry changes")
    args = parser.parse_args()
    anchors = json.loads(args.objects.read_text()) if args.objects else []
    cv.setNumThreads(1)
    profiles = json.loads(args.cast.read_text())
    by_series = {p["series"]: p for p in profiles}
    if len(profiles) != len(by_series):
        raise ValueError("Duplicate series")
    with detector(args.model) as engine, args.performance.open() as rows:
        for line in rows:
            row = json.loads(line)
            result = {key: row[key] for key in ("series", "file", "media_sha256")}
            try:
                path = validated(args.root.resolve(strict=True), by_series, row)
                objects = [ObjectTrack(a) for a in anchors if all(a[key] == row[key]
                                                                for key in ("series", "file", "media_sha256"))]
                analysis = inspect(path, row, engine, objects)
                if args.scan_deformations:
                    analysis["deformations"] = list(find_regions(path, deformation=True))
                if digest(path) != row["media_sha256"]:
                    raise ValueError("Source changed")
                result.update(analysis)
            except (OSError, ValueError, KeyError, cv.error) as error:
                result["error"] = str(error)
            print(json.dumps(result, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    main()
