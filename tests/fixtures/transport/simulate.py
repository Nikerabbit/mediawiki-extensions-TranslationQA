"""Serve a single offline scenario for independent MediaWiki dispatcher processes."""
import json
from pathlib import Path
import socket
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / "transport"))
import batch
import gateway


class Simulation:
    def __init__(self):
        self.ids = []
        self.ready = False
        self.polls = 0

    def proxy(self, method, path, payload):
        if (method, path) == ("GET", "/api/v1/key"):
            assert not self.ids
            remaining = 1 if self.ready else 0
            self.ready = True
            return 200, {"data": dict(limit=2, limit_remaining=remaining, limit_reset=None)}
        meta = dict(id="batch_simulation", endpoint=batch.ENDPOINT)
        if (method, path) == ("POST", batch.PATH):
            assert self.ready and not self.ids
            requests = json.loads(payload)["requests"]
            assert len(requests) == 2
            for request in requests:
                content = request["body"]["messages"][1]["content"]
                assert [item["id"] for item in json.loads(content)] == [1, 2]
                self.ids.append(request["custom_id"])
            return 202, meta
        assert path == batch.PATH + "/" + meta["id"] and self.ids
        if method == "DELETE":
            assert self.polls == 2
            return 200, {"deletion": {"openrouter": "deleted"}}
        assert method == "GET"
        self.polls += 1
        if self.polls == 1:
            return 200, dict(meta, status="in_progress")
        results = []
        content = (Path(__file__).parents[2] / "phpunit/fixtures/Evaluation/screening.json").read_text()
        choice = dict(finish_reason="stop", message=dict(content=content))
        for key in reversed(self.ids):
            response = dict(status_code=200, body=dict(choices=[choice]))
            results.append(dict(custom_id=key, response=response))
        return 200, dict(meta, status="completed", results=results)


def main(path):
    simulation = Simulation()
    gateway.configuration = lambda: ("synthetic/model", 2, None)
    gateway.proxy_call = simulation.proxy
    with socket.socket(socket.AF_UNIX) as server:
        server.settimeout(45)
        server.bind(path)
        server.listen()
        for _ in range(6):
            conn, _ = server.accept()
            with conn, conn.makefile("rb") as stream:
                conn.settimeout(10)
                conn.sendall(gateway.exchange(stream))


if __name__ == "__main__":
    main(sys.argv[1])
