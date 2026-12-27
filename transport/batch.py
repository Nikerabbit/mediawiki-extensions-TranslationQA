"""OpenRouter inline chat batches. One operation per call, no credentials or network."""
import json
import math
import re
from dataclasses import dataclass

ENDPOINT = "/v1/chat/completions"
PATH = "/api/v1/batches"
MAX_REQUESTS = 50
FINAL = {"completed", "failed", "expired", "cancelled"}
MAX_CONTENT_BYTES = 65536
MAX_RESPONSE_BYTES = 65400
MAX_RESPONSE_DEPTH = 6


@dataclass(frozen=True)
class Receipt:
    """Only these fields need to survive between submit and poll."""
    batch: str
    ids: tuple[str, ...]

    def __post_init__(self):
        if not isinstance(self.batch, str) or not re.fullmatch(r"batch[-_][A-Za-z0-9_-]{1,120}", self.batch):
            raise ValueError("Invalid batch ID")
        object.__setattr__(self, "ids", tuple(self.ids))
        validate_ids(self.ids)


def validate_ids(ids):
    if not 1 <= len(ids) <= MAX_REQUESTS or any(
        not isinstance(i, str) or not re.fullmatch("[0-9a-f]{32}", i) for i in ids
    ) or len(set(ids)) != len(ids):
        raise ValueError("Invalid request membership")


def encode(value):
    return json.dumps(value, ensure_ascii=False, allow_nan=False, separators=(",", ":")).encode()


def budget_ready(call, ceiling, reset):
    """Fail closed on an unavailable, unlimited or unexpectedly configured ordinary key."""
    try:
        status, reply = call("GET", "/api/v1/key", None)
        data = reply["data"]
        limit, left = data["limit"], data["limit_remaining"]
        effective = data.get("effective_budget")
        remaining = effective["remaining_usd"] if effective is not None else left
        return (status == 200 and reset in (None, "monthly") and data["limit_reset"] == reset
                and all(type(v) in (float, int) and 0 < v < math.inf for v in (limit, left, remaining, ceiling))
                and left <= limit <= ceiling)
    except (OSError, KeyError, TypeError, ValueError):
        return False


def submit(call, model, envelopes):
    """Call POST exactly once. An uncertain outcome must never trigger automatic resubmission."""
    if not 1 <= len(envelopes) <= MAX_REQUESTS:
        raise ValueError("Invalid batch size")
    requests = []
    for entry in envelopes:
        if set(entry) != {"id", "body"} or not isinstance(entry["body"], dict):
            raise ValueError("Invalid screening request")
        body = entry["body"]
        if set(body) != {"messages", "reasoning", "response_format", "max_completion_tokens"} or (
            body["max_completion_tokens"] != 1024 or len(encode(body)) > 65536
        ):
            raise ValueError("Unexpected chat options")
        requests.append({"custom_id": entry["id"], "body": body})
    ids = tuple(r["custom_id"] for r in requests)
    validate_ids(ids)
    payload = dict(endpoint=ENDPOINT, model=model, completion_window="24h", requests=requests)
    try:
        status, data = call("POST", PATH, encode(payload))
    except OSError:
        return "uncertain", None
    if status == 402:
        return "budget-blocked", None
    if status != 202 or not isinstance(data, dict) or data.get("endpoint") != ENDPOINT:
        return "uncertain", None
    try:
        return "accepted", Receipt(data.get("id"), ids)
    except ValueError:
        return "uncertain", None


def parse(raw):
    def unique(pairs):
        result = dict(pairs)
        if len(result) != len(pairs):
            raise ValueError("Duplicate JSON field")
        return result

    def invalid_constant(_):
        raise ValueError("Invalid JSON number")

    return json.loads(raw, object_pairs_hook=unique, parse_constant=invalid_constant)


def safe_value(value, depth=0):
    """Bound JSON containers and reject values PHP cannot safely decode."""
    if isinstance(value, (dict, list)):
        if depth >= MAX_RESPONSE_DEPTH:
            return False
        if isinstance(value, dict):
            return all(not key.startswith("\0") and safe_value(key, depth + 1)
                       and safe_value(item, depth + 1) for key, item in value.items())
        return all(safe_value(item, depth + 1) for item in value)
    if isinstance(value, str):
        value.encode("utf-8")
        return True
    if type(value) in (int, float):
        return math.isfinite(float(value))
    return value is None or type(value) is bool


def normalize(row):
    """Classify transport failures, forwarding only bounded model JSON to MediaWiki."""
    try:
        response = row.get("response")
        if row.get("error") or not isinstance(response, dict) or response.get("status_code") != 200:
            return {"status": "provider-failure"}
        body = response.get("body")
        if isinstance(body, dict) and body.get("error"):
            return {"status": "provider-failure"}
        choices = body.get("choices") if isinstance(body, dict) else None
        if choices is None or choices == []:
            return {"status": "provider-failure"}
        if not isinstance(choices, list) or len(choices) != 1:
            return {"status": "malformed"}
        choice = choices[0]
        if isinstance(choice, dict) and choice.get("error"):
            return {"status": "provider-failure"}
        if not isinstance(choice, dict) or not isinstance(choice.get("finish_reason"), str):
            return {"status": "malformed"}
        if choice["finish_reason"] == "length":
            return {"status": "malformed"}
        if choice["finish_reason"] != "stop":
            return {"status": "provider-failure"}
        content = choice["message"]["content"]
        if not isinstance(content, str) or len(content.encode("utf-8")) > MAX_CONTENT_BYTES:
            return {"status": "malformed"}
        value = parse(content)
        if isinstance(value, dict) and safe_value(value) and len(encode(value)) <= MAX_RESPONSE_BYTES:
            return {"status": "response", "response": value}
    except (ValueError, KeyError, TypeError, RecursionError, OverflowError):
        pass
    return {"status": "malformed"}


def poll(call, receipt):
    """One bounded poll. A repeated final GET is safe until local results are committed."""
    try:
        status, data = call("GET", PATH + "/" + receipt.batch, None)
    except OSError:
        return {"state": "retry"}
    if status == 429 or status >= 500:
        return {"state": "retry"}
    if status == 410:
        # Stored results expired. Preserve previously imported requests on replay.
        return {"state": "expired", "cost": None,
                "replies": [{"id": key, "status": "provider-failure"} for key in receipt.ids]}
    if status != 200 or not isinstance(data, dict) or data.get("id") != receipt.batch or (
        data.get("endpoint") != ENDPOINT
    ):
        return {"state": "inspect"}
    state = data.get("status")
    rows = data.get("results")
    if state in ("validating", "in_progress", "finalizing", "cancelling") or (
        state == "completed" and rows is None
    ):
        return {"state": "waiting"}
    if not isinstance(state, str) or state not in FINAL:
        return {"state": "inspect"}
    usage = data.get("usage")
    cost = usage.get("cost") if isinstance(usage, dict) else None
    if type(cost) not in (int, float) or not 0 <= cost < math.inf:
        cost = None
    found = {}
    if rows is None:
        rows = []
    if not isinstance(rows, list) or len(rows) > len(receipt.ids):
        return {"state": "inspect"}
    for row in rows:
        key = row.get("custom_id") if isinstance(row, dict) else None
        if key not in receipt.ids or key in found:
            return {"state": "inspect"}
        found[key] = normalize(row)
    if state == "completed" and len(found) != len(receipt.ids):
        return {"state": "inspect"}
    return {
        "state": state, "cost": cost,
        "replies": [{"id": key, **found.get(key, {"status": "provider-failure"})} for key in receipt.ids],
    }


def cleanup(call, receipt):
    """Caller must first confirm local import. Never repeat a POST on cleanup failure."""
    try:
        status, data = call("DELETE", PATH + "/" + receipt.batch, None)
    except OSError:
        return "retry"
    if status in (404, 410):
        return "inspect"
    deletion = data.get("deletion") if isinstance(data, dict) else None
    if status == 200 and isinstance(deletion, dict) and deletion.get("openrouter") == "deleted":
        return "deleted"
    return "retry" if status in (409, 429) or status >= 500 else "inspect"
