"""Notify Packagist after a version tag is pushed."""
import json
import os
import urllib.request

credentials = os.environ["PACKAGIST_USERNAME"] + ":" + os.environ["PACKAGIST_API_TOKEN"]
if not all(os.environ.get(k) for k in ("PACKAGIST_USERNAME", "PACKAGIST_API_TOKEN")):
    raise SystemExit("Packagist credentials are required")
request = urllib.request.Request(
    "https://packagist.org/api/update-package",
    data=json.dumps({"repository": "https://github.com/" + os.environ["GITHUB_REPOSITORY"]}).encode(),
    headers={"Content-Type": "application/json", "Authorization": "Bearer " + credentials},
    method="POST",
)
with urllib.request.urlopen(request, timeout=60) as response:
    print("Packagist update requested:", response.status)
