#!/usr/bin/env python3
"""Handle one TranslationQA scheduler request on a systemd-accepted socket."""

import http.client
import json
import math
import os
from pathlib import Path
import re
import signal
import socket
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
import batch

HOST = "openrouter.ai"
KEY_PATH = "/api/v1/key"
DATA = Path(__file__).resolve().parents[1] / "data"
MAX_INPUT = 4 * 1024 * 1024
MAX_OUTPUT = 8 * 1024 * 1024
IO_TIMEOUT = 20
DEADLINE = 30
MODEL = re.compile(
    r"[A-Za-z0-9][A-Za-z0-9._-]{0,62}/[A-Za-z0-9][A-Za-z0-9._-]{0,126}(?::[A-Za-z0-9_-]{1,63})?"
)
FIELDS = {"sourceLanguage": 20, "language": 20, "source": 4096, "translation": 4096}
PROXY = "/run/openrouter/api.sock"


def check_item(item, index):
    if not isinstance(item, dict) or type(item.get("id")) is not int or item["id"] != index:
        raise ValueError("Invalid item ID")
    fields = FIELDS | {"documentation": 2048} if "documentation" in item else FIELDS
    if set(item) != {"id", *fields}:
        raise ValueError("Invalid item fields")
    for field, limit in fields.items():
        value = item[field]
        if not isinstance(value, str) or not 1 <= len(value.encode("utf-8")) <= limit:
            raise ValueError("Invalid item value")


def check_body(body, prompt, response_format):
    if not isinstance(body, dict) or set(body) != {
        "messages", "reasoning", "response_format", "max_completion_tokens"
    } or len(batch.encode(body)) > 65536:
        raise ValueError("Invalid chat body")
    tokens = body["max_completion_tokens"]
    if type(tokens) is not int or tokens != 1024 or body["reasoning"] != {"effort": "none"}:
        raise ValueError("Invalid generation options")
    # Compare canonical encodings to distinguish JSON booleans from integers.
    if schema_encoding(body["response_format"]) != response_format:
        raise ValueError("Invalid response format")
    messages = body["messages"]
    if not isinstance(messages, list) or len(messages) != 2 or messages[0] != {
        "role": "system", "content": prompt
    }:
        raise ValueError("Invalid messages")
    message = messages[1]
    if not isinstance(message, dict) or set(message) != {"role", "content"} or (
        message["role"] != "user" or not isinstance(message["content"], str)
    ):
        raise ValueError("Invalid user message")
    items = batch.parse(message["content"])
    if not isinstance(items, list) or not 1 <= len(items) <= 10:
        raise ValueError("Invalid item count")
    for index, item in enumerate(items, start=1):
        check_item(item, index)


def check_submission(requests):
    if not isinstance(requests, list) or not 1 <= len(requests) <= batch.MAX_REQUESTS:
        raise ValueError("Invalid batch size")
    prompt = (DATA / "reason-first.prompt.txt").read_bytes().decode("utf-8")
    schema = batch.parse((DATA / "reason-first.schema.json").read_text(encoding="utf-8"))
    response_format = dict(type="json_schema", json_schema=dict(name="translation_qa", strict=True, schema=schema))
    expected_format = schema_encoding(response_format)
    ids = []
    for request in requests:
        if not isinstance(request, dict) or set(request) != {"id", "body"}:
            raise ValueError("Invalid batch request")
        ids.append(request["id"])
        check_body(request["body"], prompt, expected_format)
    batch.validate_ids(ids)


def schema_encoding(value):
    return json.dumps(value, allow_nan=False, sort_keys=True, separators=(",", ":")).encode()


class ProxyConnection(http.client.HTTPConnection):
    def __init__(self):
        super().__init__(HOST, timeout=IO_TIMEOUT)

    def connect(self):
        sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        try:
            sock.settimeout(self.timeout)
            sock.connect(PROXY)
        except OSError:
            sock.close()
            raise
        self.sock = sock


def proxy_call(method, path, payload):
    connection = ProxyConnection()
    try:
        connection.request(method, path, body=payload, headers={
            "Accept": "application/json",
            "Content-Type": "application/json",
        })
        with connection.getresponse() as response:
            if not 100 <= response.status <= 599:
                raise ValueError("Invalid response status")
            if not 200 <= response.status < 300:
                return response.status, {}
            length = response.length
            if length is not None and length > MAX_OUTPUT:
                raise ValueError("Oversized response")
            raw = response.read(MAX_OUTPUT + 1)
            if len(raw) > MAX_OUTPUT or (length is not None and len(raw) != length):
                raise ValueError("Invalid response size")
            data = batch.parse(raw.decode("utf-8"))
            if not isinstance(data, dict):
                raise ValueError("Invalid response object")
            return response.status, data
    except (OSError, ValueError, RecursionError, http.client.HTTPException):
        return 502, {}
    finally:
        connection.close()


def configuration():
    model = os.environ.get("TQA_MODEL", "")
    reset = os.environ.get("TQA_RESET")
    if not MODEL.fullmatch(model) or reset not in ("monthly", "never"):
        raise ValueError("Missing or invalid gateway configuration")
    ceiling = float(os.environ.get("TQA_CEILING", ""))
    if not math.isfinite(ceiling) or ceiling <= 0:
        raise ValueError("Invalid budget ceiling")
    return model, ceiling, None if reset == "never" else reset


def dispatch(operation):
    action = operation["action"]
    try:
        model, ceiling, reset = configuration()
    except (ValueError, KeyError):
        if action == "submit":
            return {"state": "not-sent"}
        raise
    call = proxy_call

    if action in ("budget", "submit"):
        if operation.get("expectedModel") != model:
            return {"state": "budget-blocked"}
    if action == "budget" and set(operation) == {"action", "expectedModel"}:
        ready = batch.budget_ready(call, ceiling, reset)
        return {"state": "ready" if ready else "budget-blocked"}
    if action == "submit":
        if set(operation) != {"action", "requests", "expectedModel"}:
            return {"state": "not-sent"}
        requests = operation["requests"]
        try:
            check_submission(requests)
        except (ValueError, KeyError, TypeError, OSError, RecursionError, OverflowError):
            return {"state": "not-sent"}
        if not batch.budget_ready(call, ceiling, reset):
            return {"state": "budget-blocked"}
        state, receipt = batch.submit(call, model, requests)
        if state == "budget-blocked":
            return {"state": state}
        return {"state": state, "batch": receipt.batch if receipt else None}
    if set(operation) != {"action", "batch", "ids"} or not isinstance(operation["ids"], list):
        raise ValueError("Invalid operation")
    receipt = batch.Receipt(operation["batch"], operation["ids"])
    if action == "poll":
        return {"batch": receipt.batch, **batch.poll(call, receipt)}
    if action == "cleanup":
        state = batch.cleanup(call, receipt)
        return {"batch": receipt.batch, "state": state}
    raise ValueError("Unknown operation")


def exchange(source):
    raw = source.read(MAX_INPUT + 1)
    if len(raw) > MAX_INPUT:
        return b""
    try:
        result = batch.encode(dispatch(batch.parse(raw.decode("utf-8"))))
        if len(result) <= MAX_INPUT:
            return result
    except (OSError, KeyError, TypeError, ValueError, RecursionError, OverflowError):
        pass
    # Close without a reply. The scheduler blocks, retries or inspects according to the operation.
    return b""


def deadline_expired(_signum, _frame):
    os._exit(1)


def main():
    # Bound repeated socket reads, and both sides of the local exchange.
    signal.signal(signal.SIGALRM, deadline_expired)
    signal.alarm(DEADLINE)
    try:
        sys.stdout.buffer.write(exchange(sys.stdin.buffer))
        sys.stdout.buffer.flush()
    except OSError:
        os._exit(1)


if __name__ == "__main__":
    main()
