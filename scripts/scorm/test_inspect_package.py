from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from zipfile import ZipFile

from inspect_package import inspect_package

MANIFEST = """<manifest xmlns="http://www.imsglobal.org/xsd/imscp_v1p1"
    xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3">
  <metadata><schema>ADL SCORM</schema><schemaversion>2004 4th Edition</schemaversion></metadata>
  <organizations default="org">
    <organization identifier="org"><item identifier="section"><item identifier="sco-item" identifierref="r1"/></item></organization>
    <organization identifier="other"><item identifier="unused-item" identifierref="r1"/></organization>
  </organizations>
  <resources><resource identifier="r1" adlcp:scormType="sco" href="indexAPI.html"/></resources>
</manifest>"""


class PackageInspectionTest(unittest.TestCase):
    def make_package(self, manifest=MANIFEST, launcher="https://packages.articulateusercontent.com/course/opaque"):
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        path = Path(directory.name) / "sample.zip"
        with ZipFile(path, "w") as archive:
            archive.writestr("imsmanifest.xml", manifest)
            if launcher is not None:
                archive.writestr("indexAPI.html", launcher)
        return path

    def test_reports_default_organization_and_host_but_never_opaque_launch_url(self):
        result = inspect_package(self.make_package())
        self.assertEqual(result["sco_items"], 1)
        self.assertEqual(result["launch_paths"], ["indexAPI.html"])
        self.assertEqual(result["connected_host_reference"], "packages.articulateusercontent.com")
        self.assertEqual(len(result["sha256"]), 64)
        self.assertNotIn("opaque", str(result))

    def test_local_export_does_not_assume_it_is_connected(self):
        result = inspect_package(self.make_package(launcher="<html>Local course shell</html>"))
        self.assertIsNone(result["connected_host_reference"])

    def test_missing_launcher_is_not_reported_as_a_success(self):
        with self.assertRaises(KeyError):
            inspect_package(self.make_package(launcher=None))

    def test_external_or_parent_launcher_is_rejected(self):
        for href in ("https://example.test/outside", "%2e%2e/indexAPI.html"):
            with self.subTest(href=href), self.assertRaisesRegex(ValueError, "local archive path"):
                inspect_package(self.make_package(MANIFEST.replace("indexAPI.html", href)))

    def test_unapproved_version_is_reported(self):
        with self.assertRaisesRegex(ValueError, "4th-edition"):
            inspect_package(self.make_package(MANIFEST.replace("4th Edition", "3rd Edition")))
