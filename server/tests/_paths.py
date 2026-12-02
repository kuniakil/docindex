"""Puts the service modules on the import path.

The tests are run from the repository root
(`python3 -m unittest discover -s server/tests`), and there the directory
`server/` is not on the import path, so `import extract` would fail. Importing
this module first adds it.
"""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
