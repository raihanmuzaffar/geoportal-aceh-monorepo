"""Shared test harness configuration.

Legacy artifacts remain exercised by historical regression tests, so the isolated
harness opts in explicitly. Production runs leave this unset and legacy targets
are rejected with ``LEGACY_TARGET_DEPRECATED``.
"""

import os

os.environ.setdefault("ML_SERVICE_API_KEY", "test-stage7o-ml-key")
os.environ.setdefault("ML_ALLOW_LEGACY_TARGETS", "1")
