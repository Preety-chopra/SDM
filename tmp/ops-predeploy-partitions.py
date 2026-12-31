import concurrent.futures
import os
import pathlib
import shutil
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET

root = pathlib.Path(tempfile.mkdtemp(prefix="sdm-predeploy-"))
source = pathlib.Path.cwd()
snapshot = root / "source"
snapshot.mkdir()
for name in ("app", "bootstrap", "config", "database", "resources", "routes", "tests", "public", "tools", "docs", "vendor"):
    shutil.copytree(source / name, snapshot / name, symlinks=True)
for name in ("artisan", "composer.json", "composer.lock", "phpunit.xml", "package.json", "README.md", ".env"):
    shutil.copy2(source / name, snapshot / name)
    if name == ".env":
        os.chmod(snapshot / name, 0o600)
for directory in ("storage/framework/cache/data", "storage/framework/sessions", "storage/framework/views", "storage/app/private", "storage/app/public", "storage/logs"):
    (snapshot / directory).mkdir(parents=True, exist_ok=True)
inventory = root / "inventory.xml"
subprocess.run(["php", "vendor/bin/phpunit", "--list-tests-xml", str(inventory)], cwd=snapshot, check=True, stdout=subprocess.DEVNULL)
ns = {"p": "https://xml.phpunit.de/testSuite"}
files = [(str(pathlib.Path(test_class.attrib["file"]).relative_to(snapshot)), len(test_class.findall("p:testMethod", ns)))
         for test_class in ET.parse(inventory).findall(".//p:testClass", ns)]
assert sum(count for _, count in files) == 2470
completed = int(sys.argv[1])
prefix = 0
remaining = []
for index, (path, count) in enumerate(files):
    if prefix + count > completed:
        remaining = files[index:]
        break
    prefix += count
assert remaining and prefix <= completed
groups = [[] for _ in range(4)]
weights = [0] * len(groups)
for path, count in sorted(remaining, key=lambda item: -item[1]):
    index = min(range(len(groups)), key=lambda i: weights[i])
    groups[index].append(path)
    weights[index] += count
assert prefix + sum(weights) == 2470
original_order = {path: index for index, (path, _) in enumerate(files)}
for group in groups:
    group.sort(key=original_order.__getitem__)
print(f"Confirmed prefix: {prefix} cases; remaining test counts: {weights}; total: {prefix + sum(weights)}", flush=True)

def run_group(index):
    directory = root / f"group-{index + 1}"
    shutil.copytree(snapshot, directory, symlinks=True)
    log = root / f"group-{index + 1}.log"
    junit = root / f"group-{index + 1}.xml"
    print(f"Group {index + 1} started: {weights[index]} cases", flush=True)
    with log.open("w") as output:
        process = subprocess.run(["php", "vendor/bin/phpunit", "--log-junit", str(junit), *groups[index]], cwd=directory, stdout=output, stderr=subprocess.STDOUT)
    result = log.read_text(encoding="utf-8", errors="replace")
    print(f"Group {index + 1} exited {process.returncode}\n" + result[-14000:], flush=True)
    if junit.exists():
        summary = ET.parse(junit).getroot()
        totals = summary.find("testsuite")
        if totals is not None:
            print(f"Group {index + 1} JUnit: " + str({key: totals.attrib.get(key) for key in ("tests", "assertions", "failures", "errors", "skipped")}), flush=True)
    return process.returncode

with concurrent.futures.ThreadPoolExecutor(max_workers=4) as executor:
    results = list(executor.map(run_group, range(len(groups))))
sys.exit(0 if all(code == 0 for code in results) else 1)
