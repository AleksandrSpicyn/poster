"""Run dialogue review and non-destructive edits on all videos in a cast archive."""

import argparse
import json
import subprocess
from pathlib import Path

import av
from faster_whisper import WhisperModel

from inspect_performance import batches, digest, local
from retime_dialogue import process


def resolve_script(folder, folders, binding, checksum):
    if binding["media_sha256"] != checksum:
        raise ValueError("Stale media binding")
    script = local(folder, binding["script"])
    if script.suffix != ".json" or any(root != folder and root.is_relative_to(folder)
                                      and script.is_relative_to(root) for root in folders):
        raise ValueError("Script outside production scope")
    if digest(script) != binding["script_sha256"]:
        raise ValueError("Stale script binding")
    return script


def run(root, profiles, bindings, output, model, language, briefs=None, previous=None):
    groups = batches(root, profiles, [])
    folders = [(root / profile.get("root", ".")).resolve(strict=True) for profile in profiles]
    known = {str((folder / path).relative_to(root)) for folder, _, files in groups for path in files}
    if bindings.keys() - known or (briefs and briefs.keys() - bindings.keys()):
        raise ValueError("Manifest references unknown media")
    if output.resolve().is_relative_to(root):
        raise ValueError("Keep results outside the source archive")
    output.mkdir()
    with (output / "results.jsonl").open("x") as stream:
        for folder, profile, files in groups:
            for path in files:
                source = local(folder, path)
                key = str(source.relative_to(root))
                report = {"file": key, "series": profile["series"], "language": language}
                try:
                    report["source_sha256"] = digest(source)
                    binding = bindings.get(key)
                    script = None
                    selector = []
                    if binding is not None:
                        script = resolve_script(folder, folders, binding, report["source_sha256"])
                        selector = binding.get("selector", [])
                        report["binding"] = binding
                    target = output / key
                    target.parent.mkdir(parents=True, exist_ok=True)
                    brief = None if briefs is None else briefs.get(key, {})
                    prior = (previous or {}).get(key)
                    process(source, script, target, model, language, report, selector, brief, prior)
                except (ValueError, KeyError, IndexError, TypeError, OSError, av.error.FFmpegError,
                        subprocess.CalledProcessError) as error:
                    report.update(status="blocked", reason=str(error))
                print(json.dumps(report, ensure_ascii=False), file=stream, flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("root", "cast", "bindings", "output"):
        parser.add_argument(name, type=Path)
    parser.add_argument("--model-dir", type=Path, required=True)
    parser.add_argument("--language", required=True)
    parser.add_argument("--montage", type=Path, help="Protect events and speech using an art brief")
    parser.add_argument("--previous", type=Path, help="Prior run containing annotated cut clocks")
    parser.add_argument("--editorial", type=Path, help="Local model and reference configuration for final checks")
    args = parser.parse_args()
    if args.editorial:
        if not args.montage:
            parser.error("--editorial requires --montage")
        from montage_report import settings, finish
        checks = settings(args.root, args.cast, args.output, args.montage, args.editorial)
        checks.model_dir = args.model_dir.resolve(strict=True)
    briefs = json.loads(args.montage.read_text()) if args.montage else None
    previous = {}
    if args.previous:
        if briefs is None:
            parser.error("--previous requires --montage")
        for line in (args.previous / "results.jsonl").read_text().splitlines():
            row = json.loads(line)
            key = row["file"]
            if row.get("media_sha256") in briefs.get(key, {}).get("sound_cues", {}):
                if digest(local(args.previous.resolve(), key)) != row["media_sha256"]:
                    raise ValueError("Changed cue reference")
                previous[key] = row
    model = WhisperModel(str(args.model_dir.resolve(strict=True)), device="cpu", compute_type="int8",
                         cpu_threads=4, local_files_only=True)
    run(args.root.resolve(strict=True), json.loads(args.cast.read_text()), json.loads(args.bindings.read_text()),
        args.output, model, args.language, briefs, previous)
    if args.editorial:
        print(json.dumps(finish(checks)))


if __name__ == "__main__":
    main()
