import json
import unittest
from unittest.mock import Mock

from fake import batch


class BatchTest(unittest.TestCase):
    def setUp(self):
        self.ids = ("a" * 32, "b" * 32)
        body = dict(messages=[], max_completion_tokens=1024, response_format={}, reasoning={})
        self.entries = [dict(id=i, body=body) for i in self.ids]
        self.data = dict(id="batch_123", endpoint=batch.ENDPOINT, status="validating")
        self.api = Mock(return_value=(202, self.data))
        state, self.receipt = batch.submit(self.api, "fake/model", self.entries)
        self.assertEqual(state, "accepted")

    def test_budget(self):
        key = dict(limit=5, limit_remaining=1, limit_reset=None)
        self.api.return_value = (200, {"data": key})
        self.assertTrue(batch.budget_ready(self.api, 5, None))
        self.assertFalse(batch.budget_ready(self.api, 4, None))
        self.assertFalse(batch.budget_ready(self.api, 5, "monthly"))
        for change in (dict(limit=None), dict(limit_remaining=0), dict(effective_budget={"remaining_usd": 0})):
            self.api.return_value = (200, {"data": key | change})
            self.assertFalse(batch.budget_ready(self.api, 5, None))

    def test_restart(self):
        method, path, raw = self.api.call_args.args
        self.assertEqual((method, path), ("POST", "/api/v1/batches"))
        self.assertEqual(list(json.loads(raw))[-1], "requests")
        saved = batch.encode(vars(self.receipt))
        self.assertNotIn(b"messages", saved)
        receipt = batch.Receipt(**json.loads(saved))
        self.assertEqual(receipt, self.receipt)
        self.api.side_effect = [(503, {}), (429, {}), (200, self.data),
                                (200, dict(self.data, status="completed", results=None))]
        for state in ["retry", "retry", "waiting", "waiting"]:
            self.assertEqual(batch.poll(self.api, receipt)["state"], state)
            self.api.assert_called_with("GET", "/api/v1/batches/batch_123", None)

    def test_submission(self):
        for result, expected in [(TimeoutError(), "uncertain"), ((402, {}), "budget-blocked"),
                                 ((503, {}), "uncertain"), ((202, dict(self.data, id="../")), "uncertain")]:
            api = Mock(side_effect=[result])
            self.assertEqual(batch.submit(api, "fake/model", self.entries), (expected, None))
            api.assert_called_once()
        with self.assertRaises(ValueError):
            batch.submit(self.api, "fake/model", self.entries * 2)
        self.api.assert_called_once()

    def test_partial(self):
        choice = dict(finish_reason="stop", message=dict(content='{"results":[]}'))
        row = dict(custom_id=self.ids[1], response=dict(status_code=200, body=dict(choices=[choice])))
        self.data.update(status="expired", usage={"cost": 0.012}, results=[row])
        self.api.return_value = (200, self.data)
        result = batch.poll(self.api, self.receipt)
        self.assertEqual(result["cost"], 0.012)
        self.assertEqual(result["replies"], [
            dict(id=self.ids[0], status="provider-failure"),
            dict(id=self.ids[1], status="response", response={"results": []})])
        choice["finish_reason"] = "length"
        self.assertEqual(batch.normalize(row), {"status": "malformed"})
        self.data["status"] = "completed"
        for rows in ([row], [row, row], [dict(custom_id="unknown"), row]):
            self.data["results"] = rows
            self.assertEqual(batch.poll(self.api, self.receipt)["state"], "inspect")
        self.data["id"] = "batch_other"
        self.assertEqual(batch.poll(self.api, self.receipt)["state"], "inspect")

    def test_bad_content_is_isolated_from_a_good_sibling(self):
        good = '{"results":[{"id":1,"reason":"","verdict":"ok","severity":"none"}]}'
        nested = '{"x":' * 13 + '0' + '}' * 13
        bad_contents = [
            nested, '{"x":' * 12 + '0' + '}' * 12, '{"x":' * 9 + '0' + '}' * 9,
            '{"\\u0000key":1}', '{"x":{"\\u0000key":1}}',
            '{"x":NaN}', '{"x":Infinity}', '{"x":1e400}', '{"x":1,"x":2}',
            '{"x":' + '9' * 400 + '}',
            '{"x":{"y":1,"y":2}}', '{"x":"\\ud800"}', '{"x":',
            '{"x":"' + '\ud800' + '"}',
            '{"x":"' + 'é' * 32768 + '"}', '{"x":"' + '\\u0001' * 11000 + '"}',
            '{"x":"' + 'a' * 65400 + '"}',
            '[]',
        ]
        for content in bad_contents:
            with self.subTest(content=content[:60]):
                rows = []
                for key, text in zip(self.ids, (content, good)):
                    choice = dict(finish_reason="stop", message=dict(content=text))
                    rows.append(dict(custom_id=key, response=dict(status_code=200, body=dict(choices=[choice]))))
                self.data.update(status="completed", results=rows)
                self.api.return_value = (200, self.data)
                result = batch.poll(self.api, self.receipt)
                self.assertEqual(result["state"], "completed")
                self.assertEqual(result["replies"], [
                    dict(id=self.ids[0], status="malformed"),
                    dict(id=self.ids[1], status="response", response=json.loads(good)),
                ])
                # The complete gateway reply must itself be encodable.
                batch.encode(result)

    def test_depth_limit_accepts_boundary_and_rejects_next_container(self):
        for depth, status in ((6, "response"), (7, "malformed")):
            content = '{"x":' * depth + '0' + '}' * depth
            row = {"response": {"status_code": 200, "body": {"choices": [
                {"finish_reason": "stop", "message": {"content": content}}]}}}
            self.assertEqual(batch.normalize(row)["status"], status)

    def test_classifies_failures_and_preserves_partial_terminal_success(self):
        choice = dict(finish_reason="stop", message=dict(content='{"results":[]}'))
        row = dict(custom_id=self.ids[1], response=dict(status_code=200, body=dict(choices=[choice])))
        for state in ("failed", "expired", "cancelled"):
            self.data.update(status=state, results=[row])
            self.api.return_value = (200, self.data)
            self.assertEqual(batch.poll(self.api, self.receipt)["replies"], [
                dict(id=self.ids[0], status="provider-failure"),
                dict(id=self.ids[1], status="response", response={"results": []}),
            ])
        for bad in (
            {"error": {"message": "private provider detail"}},
            {"response": {"status_code": 503}},
            {"response": {"status_code": 200, "body": {"choices": [{"error": {"code": 503}}]}}},
            {"response": {"status_code": 200, "body": {"error": {"message": "private"}}}},
            {"response": {"status_code": 200, "body": {"choices": []}}},
            {"response": {"status_code": 200, "body": {"choices": [
                {"finish_reason": "error", "message": {"content": "private"}}]}}},
        ):
            self.assertEqual(batch.normalize(bad), {"status": "provider-failure"})
        for bad in (
            {"response": {"status_code": 200, "body": {"choices": [{}]}}},
            {"response": {"status_code": 200, "body": {"choices": [
                {"finish_reason": "length", "message": {"content": "{}"}}]}}},
        ):
            self.assertEqual(batch.normalize(bad), {"status": "malformed"})

    def test_expired_artifacts(self):
        self.api.return_value = (410, {})
        self.assertEqual(batch.poll(self.api, self.receipt), {
            "state": "expired", "cost": None,
            "replies": [{"id": key, "status": "provider-failure"} for key in self.ids],
        })
        self.api.return_value = (404, {})
        self.assertEqual(batch.poll(self.api, self.receipt), {"state": "inspect"})

    def test_cleanup(self):
        for status in (409, 429, 503, 404, 410, 403):
            self.api.return_value = (status, {})
            expected = "retry" if status in (409, 429, 503) else "inspect"
            self.assertEqual(batch.cleanup(self.api, self.receipt), expected)
        self.api.return_value = (200, {"deletion": {"openrouter": "deleted"}})
        self.assertEqual(batch.cleanup(self.api, self.receipt), "deleted")
        self.api.assert_called_with("DELETE", "/api/v1/batches/batch_123", None)
