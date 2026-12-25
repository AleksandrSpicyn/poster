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
    mode = binding.get("dialogue_mode", "script")
    if mode not in ("script", "nonverbal"):
        raise ValueError("Unknown script dialogue mode")
    extensions = (".json", ".md") if mode == "nonverbal" else (".json",)
    if script.suffix not in extensions or any(root != folder and root.is_relative_to(folder)
                                      and script.is_relative_to(root) for root in folders):
        raise ValueError("Script outside production scope")
    if digest(script) != binding["script_sha256"]:
        raise ValueError("Stale script binding")
    return script


def series_dialogue_policy(folder, folders, profile):
    policy = profile.get("dialogue_policy")
    if policy is None:
        return None
    if not isinstance(policy, dict) or policy.get("mode") != "nonverbal":
        raise ValueError("Invalid series dialogue policy")
    script = local(folder, policy["source"])
    if (script.suffix != ".md" or any(root != folder and root.is_relative_to(folder)
                                     and script.is_relative_to(root) for root in folders)
            or digest(script) != policy["sha256"] or not isinstance(policy.get("instruction"), str)
            or not policy["instruction"].strip() or policy["instruction"] not in script.read_text()):
        raise ValueError("Stale or foreign series direction")
    return policy


def spoken_language(default, profile, binding):
    language = (binding or {}).get("language", profile.get("language", default))
    if not isinstance(language, str) or not language or language != language.lower():
        raise ValueError("Expected a lowercase recognition language code")
    return language


def load_recognizer(directory):
    return WhisperModel(str(directory.resolve(strict=True)), device="cpu", compute_type="int8",
                        cpu_threads=4, local_files_only=True)


def recognizers(default_dir, overrides, languages):
    models, result = {}, {}
    for language in sorted(languages):
        path = overrides.get(language, default_dir)
        if path not in models:
            models[path] = load_recognizer(path)
        model = models[path]
        if language not in model.supported_languages:
            raise ValueError(f"Local speech model does not support {language}")
        result[language] = model
    return result


def run(root, profiles, bindings, output, model, language, briefs=None, previous=None):
    groups = batches(root, profiles, [])
    folders = [(root / profile.get("root", ".")).resolve(strict=True) for profile in profiles]
    known = {str((folder / path).relative_to(root)) for folder, _, files in groups for path in files}
    if bindings.keys() - known or (briefs and briefs.keys() - bindings.keys()):
        raise ValueError("Manifest references unknown media")
    if output.resolve().is_relative_to(root):
        raise ValueError("Keep results outside the source archive")
    policies = {profile["series"]: series_dialogue_policy(folder, folders, profile) for folder, profile, _ in groups}
    output.mkdir()
    with (output / "results.jsonl").open("x") as stream:
        for folder, profile, files in groups:
            for path in files:
                source = local(folder, path)
                key = str(source.relative_to(root))
                selected = spoken_language(language, profile, bindings.get(key))
                recognizer = model[selected] if isinstance(model, dict) else model
                report = {"file": key, "series": profile["series"], "language": selected}
                try:
                    report["source_sha256"] = digest(source)
                    binding = bindings.get(key)
                    if binding is None and policies[profile["series"]]:
                        report["series_dialogue_policy"] = policies[profile["series"]]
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
                    process(source, script, target, recognizer, selected, report, selector, brief, prior)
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
    profiles = json.loads(args.cast.read_text())
    bindings = json.loads(args.bindings.read_text())
    root = args.root.resolve(strict=True)
    languages = {spoken_language(args.language, profile, bindings.get(str((folder/path).relative_to(root))))
                 for folder, profile, files in batches(root, profiles, []) for path in files}
    model = recognizers(args.model_dir, checks.language_models if args.editorial else {}, languages)
    run(root, profiles, bindings,
        args.output, model, args.language, briefs, previous)
    if args.editorial:
        print(json.dumps(finish(checks)))


if __name__ == "__main__":
    main()
