#!/usr/bin/env python3
"""Bounded stdlib fake for the TranslationQA transport contract."""

import json
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "transport"))
import batch

MAX_ENVELOPE_BYTES = 66000
REQUEST_ID = re.compile(r"[0-9a-f]{32}\Z")


def fail():
    # Keep errors off stdout: the transport protocol has one JSON response only.
    raise SystemExit(1)


def main():
    raw = sys.stdin.buffer.read(MAX_ENVELOPE_BYTES + 1)
    if len(raw) > MAX_ENVELOPE_BYTES:
        fail()
    try:
        envelope = json.loads(raw)
    except (ValueError, RecursionError):
        fail()
    if not isinstance(envelope, dict) or set(envelope) != {"id", "body"}:
        fail()
    request_id = envelope["id"]
    body = envelope["body"]
    if not isinstance(request_id, str) or not REQUEST_ID.fullmatch(request_id):
        fail()
    if not isinstance(body, dict):
        fail()

    messages = body.get("messages")
    if not isinstance(messages, list):
        fail()
    user_content = None
    for message in messages:
        if isinstance(message, dict) and message.get("role") == "user":
            user_content = message.get("content")
            break
    if not isinstance(user_content, str):
        fail()
    try:
        items = json.loads(user_content)
    except (ValueError, RecursionError):
        fail()
    if not isinstance(items, list) or not items:
        fail()

    ids = []
    for item in items:
        if not isinstance(item, dict) or not isinstance(item.get("id"), int) or isinstance(item.get("id"), bool):
            fail()
        ids.append(item["id"])

    first_id = ids[0]
    results = []
    for item_id in reversed(ids):
        if item_id == first_id:
            results.append({
                "id": item_id,
                "reason": "Synthetic high-severity syntax issue for transport testing.",
                "verdict": "syntax",
                "severity": "high",
            })
        else:
            results.append({"id": item_id, "reason": "", "verdict": "ok", "severity": "none"})

    def api(method, path, payload):
        if method == "POST":
            request = json.loads(payload)["requests"][0]
            if request["body"] != body or request["custom_id"] != request_id:
                fail()
            return 202, {"endpoint": batch.ENDPOINT, "id": "batch_synthetic"}
        if method != "GET" or path != batch.PATH + "/batch_synthetic":
            fail()
        choice = {"finish_reason": "stop", "message": {"content": json.dumps({"results": results})}}
        response = {"status_code": 200, "body": {"choices": [choice]}}
        return 200, {"endpoint": batch.ENDPOINT, "id": "batch_synthetic", "status": "completed",
                     "results": [{"custom_id": request_id, "response": response}]}

    try:
        _, receipt = batch.submit(api, "synthetic/model", [envelope])
        reply = batch.poll(api, receipt)["replies"][0]
        if reply["status"] != "response":
            fail()
        output = {"id": reply["id"], "response": reply["response"]}
    except (ValueError, KeyError, TypeError, RecursionError):
        fail()
    sys.stdout.write(json.dumps(output, separators=(",", ":")) + "\n")


if __name__ == "__main__":
    main()
