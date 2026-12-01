"""Prepare the disposable source copy; never change the checked-out Gate."""
import os
import pathlib
import re
import sys

root = pathlib.Path(sys.argv[1])
if (
    not re.fullmatch(r"/tmp/roxifile-pg-test\.[A-Za-z0-9]{8}", str(root))
    or root.resolve() != root
    or root.stat().st_uid != os.getuid()
    or root.stat().st_mode & 0o777 != 0o700
):
    raise SystemExit("Private PostgreSQL cluster required")

project = root / "http"
if project.resolve() != project or not project.is_dir() or (project / ".env").exists():
    raise SystemExit("Private PostgreSQL source copy required")


def replace_once(relative, old, new):
    file = project / relative
    if file.is_symlink() or not file.resolve().is_relative_to(project):
        raise SystemExit("Unsafe source copy")
    content = file.read_text()
    if content.count(old) != 1:
        raise SystemExit(f"Unexpected source in {relative}; refusing to patch copy")
    file.write_text(content.replace(old, new))


replace_once(
    "tests/TestCase.php",
    "$app = parent::createApplication();",
    "$app = parent::createApplication();\n"
    "        \\Tests\\Concurrency\\PostgresHttpIsolation::verifyApplication($app);\n"
    "        return $app;\n",
)
# The original SQLite-only gate is separately exercised by the ordinary suite
# and the primitive PG runner. Only this disposable HTTP copy uses PG instead.
replace_once(
    "app/Http/Middleware/RequireEncryptedGrantCandidate.php",
    "        abort_unless(app()->environment('testing')",
    "        abort_unless(app()->environment('testing') && config('encrypted-sharing.test_candidate') === true, 404);\n"
    "        \\Tests\\Concurrency\\PostgresHttpIsolation::verifyApplication(app());\n"
    "        return;\n"
    "        abort_unless(app()->environment('testing')",
)
xml = project / "phpunit.xml"
content = xml.read_text()
content = content.replace('bootstrap="vendor/autoload.php"', 'bootstrap="tests/Concurrency/postgres-http-bootstrap.php"')
content = re.sub(r'^\s*<env name="DB_[^"]+"[^\n]*\n', '\n', content, flags=re.M)
xml.write_text(content)
