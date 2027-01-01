"""Shared HTTP evidence for the three new routes on the disposable P0 database."""
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
import urllib.request


def check_endpoints(post, fixture, ports, timings, auth, legacy_gjp, level, require):
    def state():
        return fixture("endpoint-state")

    def parallel(path, requests, label):
        def call(pair):
            index, data = pair
            return post(path, data, label, worker=index % len(ports))

        with ThreadPoolExecutor(max_workers=len(ports)) as workers:
            return list(workers.map(call, enumerate(requests)))

    restore = "/database/restoreGJItems.php"
    snapshot = "12,87,1|33,100,2|91,45,1"
    require(post(restore, auth) == "-1", "Missing snapshot")
    require(post("/database/submitGJUserInfo.php", dict(auth, levelsInfo=snapshot)) == "1",
            "Snapshot submission")
    before = state()
    require(before["snapshots"] == [{"account_id": 1, "payload_sha256": hashlib.sha256(
        snapshot.encode()).hexdigest()}], "Snapshot owner or digest")
    for invalid in (dict(auth, gjp2="bad"), dict(auth, accountID=2), dict(auth, accountID="1x")):
        require(post(restore, invalid) == "-1", "Invalid snapshot access")
    require(parallel(restore, [auth] * 30, "restoreGJItems") == [snapshot] * 30
            and state() == before, "Concurrent snapshot reads changed data or wire bytes")

    rate = "/database/rateGJLevel.php"
    rating = dict(gameVersion=21, binaryVersion=35, accountID=1, gjp=legacy_gjp, levelID=level, rating=2)
    require(post(rate, rating) == "-1", "Regular user rated difficulty")
    fixture("owner-role")
    try:
        for invalid in (dict(rating, gjp="bad"), dict(rating, rating=99), dict(rating, levelID=999999)):
            require(post(rate, invalid) == "-1", "Invalid legacy rating")
        require(state() == before, "Rejected rating changed level or audit")
        ratings = [2, 4, 5] * 10
        require(parallel(rate, [dict(rating, rating=n) for n in ratings], "rateGJLevel") == ["1"] * 30,
                "Concurrent legacy difficulty response")
        after = state()
        audit = after["ratings"]
        require(len(audit) == len(ratings) and all(str(row["level_id"]) == level for row in audit),
                "Missing or foreign difficulty audit")
        applied = [json.loads(row["details"])["rating"] for row in audit]
        require(sorted(applied) == sorted(ratings), "Lost difficulty writes")
        expected = before["levels"]
        for row in expected:
            if str(row["level_id"]) == level:
                row.update(difficulty=applied[-1] * 10, auto_level=0, demon=0)
        require(after["levels"] == expected, "Difficulty diverged from audit or changed stars/features")
    finally:
        fixture("user-role")

    activate = "/database/accounts/activate.php"
    token = fixture("activation-token")
    with urllib.request.urlopen("http://127.0.0.1:%d%s?token=%s" % (ports[0], activate, token),
                                timeout=15) as page:
        require(b'method="post"' in page.read() and page.headers.get("Referrer-Policy") == "no-referrer"
                and "no-store" in page.headers.get("Cache-Control", ""), "Unsafe activation preview")
    require(post(activate, {"mail": "p0inactive@example.invalid"}) == "-1"
            and post(activate, {"token[]": token}) == "-1", "Invalid activation accepted")
    before = state()
    require(before["active"] == 0 and before["tokens"] == 1, "Preview consumed token")
    success = "Account was successfully activated!"
    for _ in range(10):
        results = parallel(activate, [{"token": token}] * 3, "activate")
        require(sorted(results) == ["-1", "-1", success], "Activation token consumed more than once")
        after = state()
        require(after == dict(before, active=1, tokens=0), "Activation changed unrelated state")
        token = fixture("activation-token")
    require(post(activate, {"token": token}) == success, "Final activation failed")

    for name in ("restoreGJItems", "rateGJLevel", "activate"):
        samples = sorted(timings[name])
        p95 = samples[(95 * len(samples) + 99) // 100 - 1]
        print("%s samples=%d p95_ms=%.3f" % (name, len(samples), p95))
        require(p95 <= 200, name + " exceeded 200 ms p95")
