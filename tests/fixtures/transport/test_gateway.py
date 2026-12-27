import copy
import io
import json
import os
from pathlib import Path
import socket
import sys
import unittest
from unittest.mock import MagicMock, call, patch

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "transport"))
import gateway
from gateway import batch


MODEL = "synthetic/model"
KEY_READY = (200, {"data": {
    "limit": 25, "limit_remaining": 25, "limit_reset": "monthly", "label": "synthetic-private-label",
}})
ACCEPTED = (202, {"endpoint": batch.ENDPOINT, "id": "batch_synthetic", "extra": "discard"})


class RoutingTest(unittest.TestCase):
    def setUp(self):
        self.enterContext(patch.dict(os.environ, {
            "TQA_MODEL": MODEL,
            "TQA_CEILING": "25",
            "TQA_RESET": "monthly",
        }, clear=True))
        self.proxy = self.enterContext(patch.object(gateway, "proxy_call"))
        prompt = (gateway.DATA / "reason-first.prompt.txt").read_text(encoding="utf-8")
        schema = json.loads((gateway.DATA / "reason-first.schema.json").read_bytes())
        items = [{"id": 1, "sourceLanguage": "en", "language": "fi", "source": "Open",
                  "translation": "Avaa", "documentation": "Synthetic button label"}]
        self.body = {
            "messages": [{"role": "system", "content": prompt},
                         {"role": "user", "content": json.dumps(items)}],
            "max_completion_tokens": 1024,
            "reasoning": {"effort": "none"},
            "response_format": {
                "type": "json_schema",
                "json_schema": {"name": "translation_qa", "strict": True, "schema": schema},
            },
        }
        self.payload = {"action": "submit", "expectedModel": MODEL, "requests": [{"id": "a" * 32, "body": self.body}]}

    def request(self, operation):
        reply = gateway.exchange(io.BytesIO(batch.encode(operation)))
        return json.loads(reply) if reply else None

    def test_submit_checks_budget_first_and_filters_receipt(self):
        self.proxy.side_effect = KEY_READY, ACCEPTED
        self.assertEqual(self.request(self.payload), {"state": "accepted", "batch": "batch_synthetic"})
        expected = dict(endpoint=batch.ENDPOINT, model=MODEL, completion_window="24h",
                        requests=[{"custom_id": "a" * 32, "body": self.body}])
        self.assertEqual(self.proxy.call_args_list, [
            call("GET", gateway.KEY_PATH, None),
            call("POST", batch.PATH, batch.encode(expected)),
        ])

    def test_readiness_and_post_fail_closed(self):
        self.proxy.return_value = KEY_READY
        self.assertEqual(self.request({"action": "budget", "expectedModel": MODEL}), {"state": "ready"})
        for data in (
            {"limit": 26}, {"limit": None}, {"limit_remaining": 0}, {"limit_reset": "never"},
            {"effective_budget": {"remaining_usd": 0}},
        ):
            with self.subTest(data=data):
                self.proxy.reset_mock()
                self.proxy.return_value = (200, {"data": KEY_READY[1]["data"] | data})
                self.assertEqual(self.request(self.payload), {"state": "budget-blocked"})
                self.proxy.assert_called_once_with("GET", gateway.KEY_PATH, None)
        for reply in ((401, {}), (200, {}), (200, {"data": {"limit": 25}})):
            with self.subTest(reply=reply):
                self.proxy.reset_mock()
                self.proxy.return_value = reply
                self.assertEqual(self.request({"action": "budget", "expectedModel": MODEL}),
                                 {"state": "budget-blocked"})
                self.proxy.assert_called_once_with("GET", gateway.KEY_PATH, None)

    def test_operator_configured_monthly_budget_is_supported(self):
        self.proxy.side_effect = KEY_READY, ACCEPTED
        self.assertEqual(self.request(self.payload), {"state": "accepted", "batch": "batch_synthetic"})
        self.assertEqual(self.proxy.call_args_list, [
            call("GET", gateway.KEY_PATH, None),
            call("POST", batch.PATH, batch.encode({
                "endpoint": batch.ENDPOINT, "model": MODEL, "completion_window": "24h",
                "requests": [{"custom_id": "a" * 32, "body": self.body}],
            })),
        ])

    def test_model_binding_rejects_before_proxy(self):
        for operation in (
            self.payload | {"expectedModel": "other/model"},
            {"action": "budget", "expectedModel": "other/model"},
        ):
            with self.subTest(operation=operation["action"]):
                self.assertEqual(self.request(operation), {"state": "budget-blocked"})
        self.proxy.assert_not_called()

    def test_reset_mismatch_rejects_budget(self):
        self.proxy.return_value = KEY_READY
        with patch.dict(os.environ, {"TQA_RESET": "never"}):
            self.assertEqual(self.request({"action": "budget", "expectedModel": MODEL}),
                             {"state": "budget-blocked"})
        self.proxy.assert_called_once_with("GET", gateway.KEY_PATH, None)

    def test_configuration_must_be_explicit(self):
        for variable in ("TQA_MODEL", "TQA_CEILING", "TQA_RESET"):
            with self.subTest(variable=variable), patch.dict(os.environ, {variable: ""}):
                self.assertIsNone(self.request({"action": "budget", "expectedModel": MODEL}))
                self.assertEqual(self.request(self.payload), {"state": "not-sent"})
        self.proxy.assert_not_called()

    def test_only_receipts_can_select_batch_paths(self):
        receipt = dict(batch="batch_synthetic", ids=["a" * 32])
        path = batch.PATH + "/batch_synthetic"
        self.proxy.return_value = (200, {"deletion": {"openrouter": "deleted"}})
        self.assertEqual(self.request(dict(action="cleanup", **receipt))["state"], "deleted")
        self.proxy.assert_called_once_with("DELETE", path, None)
        self.proxy.reset_mock()
        for action in ("poll", "cleanup"):
            for name in ("proxy://openrouter.ai" + path, "batch_../key", "batch_a?", "batch_a%2f"):
                self.assertIsNone(self.request(dict(receipt, batch=name, action=action)))
        self.assertIsNone(self.request(dict(action="budget", expectedModel=MODEL, path=path)))
        self.assertIsNone(self.request(dict(method="DELETE", path=path, payload=None)))
        self.proxy.assert_not_called()

    def test_rejects_batch_and_chat_overrides_before_network(self):
        for change in (
            {"model": "other/model"}, {"endpoint": "/v1/embeddings"}, {"completion_window": "1h"},
            {"requests": self.payload["requests"] * 51}, {"requests": self.payload["requests"] * 2},
            {"provider": {"sort": "price"}},
        ):
            with self.subTest(fields=tuple(change)):
                self.assertEqual(self.request(self.payload | change), {"state": "not-sent"})
        for change in (
            {"tools": []}, {"plugins": []}, {"reasoning": {"effort": "high"}},
            {"max_completion_tokens": 1024.0},
            {"messages": self.body["messages"] + [{"role": "user", "content": "extra"}]},
        ):
            with self.subTest(fields=tuple(change)):
                payload = self.payload | {"requests": [{"id": "a" * 32, "body": self.body | change}]}
                self.assertEqual(self.request(payload), {"state": "not-sent"})
        self.body["response_format"]["json_schema"]["strict"] = 1
        self.assertEqual(self.request(self.payload), {"state": "not-sent"})
        self.proxy.assert_not_called()

    def test_rejects_unexpected_or_oversized_items(self):
        for change in ({"source": "日" * 1366}, {"id": True}, {"extra": "value"}, {"documentation": ""}):
            with self.subTest(fields=tuple(change)):
                payload = copy.deepcopy(self.payload)
                message = payload["requests"][0]["body"]["messages"][1]
                item, = json.loads(message["content"])
                message["content"] = json.dumps([item | change], ensure_ascii=False)
                self.assertEqual(self.request(payload), {"state": "not-sent"})
        self.body["messages"][1]["content"] = " " * 65536
        self.assertEqual(self.request(self.payload), {"state": "not-sent"})
        self.proxy.assert_not_called()

    def test_submit_refused_before_acceptance(self):
        self.proxy.side_effect = KEY_READY, (402, {})
        self.assertEqual(self.request(self.payload), {"state": "budget-blocked"})

    def test_rejects_bad_receipt(self):
        self.proxy.side_effect = KEY_READY, (202, {"endpoint": batch.ENDPOINT, "id": "batch_../"})
        self.assertEqual(self.request(self.payload), {"state": "uncertain", "batch": None})

    def test_inbound_and_outbound_limits(self):
        for raw in (b"", b"{}", b'{"action":"budget","action":"budget"}', b'{"x":NaN}',
                    b" " * (gateway.MAX_INPUT + 1)):
            self.assertEqual(gateway.exchange(io.BytesIO(raw)), b"")
        self.proxy.assert_not_called()
        with patch.object(gateway, "dispatch", return_value={"text": "x" * gateway.MAX_INPUT}):
            self.assertIsNone(self.request({"action": "budget", "expectedModel": MODEL}))

    def test_poll_encodes_only_safe_results_and_closed_failures(self):
        ids = ["a" * 32, "b" * 32, "c" * 32]
        contents = ['{"\\u0000bad":1}', '{"results":[]}', None]
        rows = []
        for key, content in zip(ids, contents):
            response = {"status_code": 200, "body": {"choices": [
                {"finish_reason": "stop", "message": {"content": content}}]}}
            rows.append({"custom_id": key, "response": response})
        rows[2] = {"custom_id": ids[2], "error": {"message": "private provider text"}}
        self.proxy.return_value = (200, {
            "id": "batch_synthetic", "endpoint": batch.ENDPOINT, "status": "completed", "results": rows,
        })
        reply = self.request({"action": "poll", "batch": "batch_synthetic", "ids": ids})
        self.assertEqual(reply["replies"], [
            {"id": ids[0], "status": "malformed"},
            {"id": ids[1], "status": "response", "response": {"results": []}},
            {"id": ids[2], "status": "provider-failure"},
        ])
        self.assertNotIn("private", json.dumps(reply))


class ProxyTest(unittest.TestCase):
    def test_uses_only_local_socket(self):
        with patch.object(socket, "socket") as create:
            connection = gateway.ProxyConnection()
            connection.connect()
            create.assert_called_once_with(socket.AF_UNIX, socket.SOCK_STREAM)
            create.return_value.connect.assert_called_once_with("/run/openrouter/api.sock")

    def test_no_ip_fallback(self):
        with patch.object(socket, "socket") as create:
            create.return_value.connect.side_effect = FileNotFoundError()
            with self.assertRaises(FileNotFoundError):
                gateway.ProxyConnection().connect()
            create.assert_called_once_with(socket.AF_UNIX, socket.SOCK_STREAM)
            create.return_value.close.assert_called_once()

    def test_ignores_redirect_and_rejects_large_or_invalid_response(self):
        for upstream_status, body, expected in (
            (302, b"", (302, {})), (429, b"", (429, {})),
            (200, b"x" * (gateway.MAX_OUTPUT + 1), (502, {})),
            (200, b"[]", (502, {})), (200, b"{}", (200, {})),
        ):
            with self.subTest(status=upstream_status, length=len(body)), (
                patch.object(gateway, "ProxyConnection")
            ) as proxy:
                connection = proxy.return_value
                response = MagicMock(status=upstream_status, length=None)
                response.read.return_value = body
                connection.getresponse.return_value.__enter__.return_value = response
                self.assertEqual(gateway.proxy_call("GET", gateway.KEY_PATH, None), expected)
                connection.request.assert_called_once()
                connection.close.assert_called_once()
                if upstream_status != 200:
                    response.read.assert_not_called()
                else:
                    response.read.assert_called_once_with(gateway.MAX_OUTPUT + 1)
