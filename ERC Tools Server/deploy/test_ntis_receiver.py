import gc
import gzip
import hashlib
import http.client
import io
import json
import shutil
import sqlite3
import sys
import tempfile
import threading
import unittest
import xml.etree.ElementTree as ET
from datetime import date, datetime, timezone
from pathlib import Path, PurePosixPath
from types import SimpleNamespace
from unittest import mock

import ntis_history
import ntis_receiver


def setUpModule():
    # Some legacy tests replace only the database directory. Give the suite an
    # isolated default snapshot path before any of those tests can write it.
    fixture = tempfile.TemporaryDirectory()
    unittest.addModuleCleanup(fixture.cleanup)
    directory = Path(fixture.name)
    settings = mock.patch.multiple(
        ntis_receiver, DATA_DIR=directory, SNAPSHOT_PATH=directory / "current" / "events.json"
    )
    settings.start()
    unittest.addModuleCleanup(settings.stop)


class StaticResolver:
    def __init__(self, road="M1", description="M1 between junctions J2 and J3"):
        self.road = road
        self.description = description

    def resolve_cached(self, latitude, longitude, source_road, resolution_db):
        return {
            "road": self.road,
            "description": self.description,
            "distanceMetres": 10.0,
        }


class MissingResolver:
    def resolve_cached(self, latitude, longitude, source_road, resolution_db):
        return None


def make_record(record_type="Accident", probability="certain", comments=None,
                validity="active", road="M1", source="", delay=0,
                overall_end=""):
    comments = comments if comments is not None else [
        f"The {road} northbound between junctions J2 and J3",
        "Road traffic collision",
        "Currently Active",
    ]
    values = "".join(f"<value>{value}</value>" for value in comments)
    return ET.fromstring(f"""
        <situationRecord xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
            id="record-1" version="3" xsi:type="{record_type}">
          <situationRecordCreationTime>2026-07-03T12:00:00Z</situationRecordCreationTime>
          <situationRecordVersionTime>2026-07-03T12:05:00Z</situationRecordVersionTime>
          <probabilityOfOccurrence>{probability}</probabilityOfOccurrence>
          <severity>medium</severity>
          <source><sourceName><values><value>{source}</value></values></sourceName>
            <sourceExtension><sourceSituation>
              <sourceSituationCreationTime>2026-07-03T12:04:00Z</sourceSituationCreationTime>
            </sourceSituation></sourceExtension>
          </source>
          <validity><validityStatus>{validity}</validityStatus>
            <validityTimeSpecification>
              <overallStartTime>2026-07-03T12:00:00Z</overallStartTime>
              {f'<overallEndTime>{overall_end}</overallEndTime>' if overall_end else ''}
            </validityTimeSpecification>
          </validity>
          <impact><delays><delayTimeValue>{delay}</delayTimeValue></delays></impact>
          <generalPublicComment><comment><values>{values}</values></comment></generalPublicComment>
          <groupOfLocations><locationForDisplay>
            <latitude>52.0</latitude><longitude>-1.0</longitude>
          </locationForDisplay>
          <locationContainedInGroup>
            <predefinedLocationReference id="link-1" />
            <locationByReferenceExtension><directionalityReference>
              <startNode id="node-1" /><startChainage>0</startChainage>
            </directionalityReference></locationByReferenceExtension>
          </locationContainedInGroup></groupOfLocations>
        </situationRecord>
    """)


class TrafficEnglandCompatibilityTests(unittest.TestCase):
    def normalise(self, record, resolver=None):
        return ntis_receiver.normalise_record(
            record,
            "situation-1",
            "2026-07-03T12:10:00Z",
            "real",
            resolver or StaticResolver(),
            None,
        )["alert"]

    def test_confirmed_current_incident_is_public(self):
        alert = self.normalise(make_record())
        self.assertEqual("INCIDENT", alert["trafficEnglandEventType"])
        self.assertTrue(alert["trafficEnglandEligible"])
        self.assertTrue(alert["trafficEnglandUnplanned"])
        self.assertTrue(alert["trafficEnglandVisible"])

    def test_abnormal_traffic_is_congestion(self):
        alert = self.normalise(make_record(record_type="AbnormalTraffic"))
        self.assertEqual("CONGESTION", alert["trafficEnglandEventType"])
        self.assertTrue(alert["trafficEnglandVisible"])

    def test_public_record_does_not_depend_on_auxiliary_network_lookup(self):
        alert = self.normalise(make_record(), MissingResolver())
        self.assertFalse(alert["networkResolved"])
        self.assertTrue(alert["trafficEnglandVisible"])

    def test_other_road_management_matches_former_public_label(self):
        alert = self.normalise(make_record(
            record_type="RoadOrCarriagewayOrLaneManagement",
            comments=[
                "The M5 southbound between junctions J14 and J15",
                "Other Road Management",
                "Currently Active",
            ],
        ))
        self.assertEqual("Road Management", alert["title"])
        self.assertIn("Reason : Road Management", alert["description"])
        self.assertNotIn("Other Road Management", alert["description"])

    def test_plain_other_road_management_matches_former_public_label(self):
        alert = self.normalise(make_record(
            record_type="RoadOrCarriagewayOrLaneManagement",
            comments=[
                "The M1 southbound between junctions J14 and J13",
                "Other",
                "Currently Active",
            ],
        ))
        self.assertEqual("Road Management", alert["title"])
        self.assertIn("Reason : Road Management", alert["description"])
        self.assertNotIn("Reason : Other", alert["description"])

    def test_plain_other_vehicle_obstruction_matches_public_bucket(self):
        alert = self.normalise(make_record(
            record_type="VehicleObstruction",
            comments=[
                "The M1 southbound between junctions J15 and J14",
                "Other",
                "Currently Active",
            ],
        ))
        self.assertEqual("Vehicle obstruction", alert["title"])
        self.assertIn("Reason : Vehicle obstruction", alert["description"])
        self.assertNotIn("Reason : Other", alert["description"])

    def test_other_authority_operation_matches_police_incident_label(self):
        alert = self.normalise(make_record(
            record_type="AuthorityOperation",
            comments=[
                "The M18 southbound between junctions J7 and J6",
                "Other",
                "Currently Active",
            ],
        ))
        self.assertEqual("Police incident", alert["title"])
        self.assertIn("Reason : Police incident", alert["description"])
        self.assertNotIn("Reason : Other", alert["description"])

    def test_fused_congestion_has_stable_rolling_identity(self):
        alert = self.normalise(make_record(
            record_type="AbnormalTraffic",
            source="Fused Traffic Data",
            delay=131,
        ))
        self.assertTrue(alert["ephemeral"])
        self.assertEqual(
            "fused-congestion:link-1:startNode=node-1,startChainage=0",
            alert["ephemeralKey"],
        )
        self.assertIn("Delay : 10 minutes", alert["description"])
        self.assertEqual("Moderate", alert["severity"])

    def test_active_record_past_its_overall_end_is_not_current(self):
        result = ntis_receiver.normalise_record(
            make_record(overall_end="2026-07-03T12:09:00Z"),
            "situation-1",
            "2026-07-03T12:10:00Z",
            "real",
            StaticResolver(),
            None,
        )
        self.assertFalse(result["current"])

    def test_current_alert_preserves_validity_window(self):
        alert = self.normalise(
            make_record(overall_end="2026-07-03T12:30:00Z")
        )
        self.assertEqual("active", alert["validityStatus"])
        self.assertEqual("2026-07-03T12:30:00Z", alert["overallEndTime"])
        self.assertTrue(ntis_receiver.cached_alert_is_current(
            alert,
            ntis_receiver.parse_iso_time("2026-07-03T12:29:00Z"),
        ))
        self.assertFalse(ntis_receiver.cached_alert_is_current(
            alert,
            ntis_receiver.parse_iso_time("2026-07-03T12:31:00Z"),
        ))

    def test_public_clearance_band_uses_uk_time_and_upper_bound(self):
        self.assertEqual(
            "2026-08-15T13:30:00+00:00",
            ntis_receiver.public_clearance_end_time(
                "The event is expected to clear between 14:15 and 14:30 "
                "on 15 August 2026"
            ),
        )

    def test_public_clearance_band_rolls_midnight_into_next_day(self):
        self.assertEqual(
            "2026-08-17T23:00:00+00:00",
            ntis_receiver.public_clearance_end_time(
                "The event is expected to clear between 23:45 and 00:00 "
                "on 17 August 2026"
            ),
        )

    def test_active_unplanned_record_past_public_clearance_is_not_current(self):
        result = ntis_receiver.normalise_record(
            make_record(comments=[
                "The M1 northbound between junctions J2 and J3",
                "Road traffic collision",
                "The event is expected to clear between 11:45 and 12:00 "
                "on 3 July 2026",
                "Currently Active",
            ]),
            "situation-1",
            "2026-07-03T12:10:00Z",
            "real",
            StaticResolver(),
            None,
        )
        self.assertFalse(result["current"])

    def test_cached_unplanned_record_lazily_uses_public_clearance(self):
        alert = {
            "validityStatus": "active",
            "overallStartTime": "2026-07-03T10:00:00Z",
            "overallEndTime": "",
            "trafficEnglandEventType": "INCIDENT",
            "description": (
                "Time To Clear : The event is expected to clear between "
                "11:45 and 12:00 on 3 July 2026"
            ),
        }
        self.assertFalse(ntis_receiver.cached_alert_is_current(
            alert,
            ntis_receiver.parse_iso_time("2026-07-03T12:10:00Z"),
        ))

    def test_public_clearance_fallback_does_not_expire_roadworks(self):
        result = ntis_receiver.normalise_record(
            make_record(record_type="MaintenanceWorks", comments=[
                "The M1 northbound between junctions J2 and J3",
                "Roadworks",
                "The event is expected to clear between 11:45 and 12:00 "
                "on 3 July 2026",
                "Currently Active",
            ]),
            "situation-1",
            "2026-07-03T12:10:00Z",
            "real",
            StaticResolver(),
            None,
        )
        self.assertTrue(result["current"])

    def test_legacy_cached_alert_without_validity_metadata_remains_current(self):
        self.assertTrue(ntis_receiver.cached_alert_is_current({"id": "legacy"}))

    def test_unconfirmed_incident_is_not_public(self):
        alert = self.normalise(make_record(probability="probable"))
        self.assertFalse(alert["confirmed"])
        self.assertFalse(alert["trafficEnglandEligible"])
        self.assertFalse(alert["trafficEnglandVisible"])

    def test_roadworks_are_not_in_default_unplanned_public_set(self):
        alert = self.normalise(make_record(record_type="MaintenanceWorks"))
        self.assertEqual("ROADWORKS", alert["trafficEnglandEventType"])
        self.assertTrue(alert["trafficEnglandEligible"])
        self.assertFalse(alert["trafficEnglandUnplanned"])
        self.assertTrue(alert["trafficEnglandVisible"])

    def test_record_without_public_presentation_is_not_public(self):
        alert = self.normalise(make_record(comments=[]))
        self.assertFalse(alert["hasPublicPresentation"])
        self.assertFalse(alert["trafficEnglandEligible"])

    def test_source_unresolved_record_remains_optional_after_network_resolution(self):
        alert = self.normalise(
            make_record(comments=["Eastern region", "Congestion"]),
            StaticResolver("A14", "A14 eastbound near junction J2"),
        )
        self.assertTrue(alert["unresolved"])
        self.assertTrue(alert["networkResolved"])
        self.assertTrue(alert["trafficEnglandEligible"])
        self.assertFalse(alert["trafficEnglandVisible"])

    def test_network_model_upgrades_a1_to_a1m(self):
        alert = self.normalise(make_record(road="A1"), StaticResolver("A1(M)"))
        self.assertEqual("A1(M)", alert["road"])
        self.assertIn("The A1(M) northbound", alert["description"])

    def test_public_snapshot_matches_former_unplanned_query(self):
        document = {
            "updatedAt": "2026-07-03T12:10:00+00:00",
            "currentRecordCount": 4,
            "alerts": [
                {
                    "id": "incident",
                    "trafficEnglandVisible": True,
                    "trafficEnglandUnplanned": True,
                },
                {
                    "id": "roadworks",
                    "trafficEnglandVisible": True,
                    "trafficEnglandUnplanned": False,
                },
                {
                    "id": "raw-hidden",
                    "trafficEnglandVisible": False,
                    "trafficEnglandUnplanned": True,
                },
                {"id": "raw-unconfirmed"},
            ],
        }
        now = ntis_receiver.parse_iso_time("2026-07-03T12:11:00Z")

        unplanned = ntis_receiver.public_snapshot(document, True, now)
        self.assertEqual(["incident"], [item["id"] for item in unplanned["alerts"]])
        self.assertEqual(1, unplanned["trafficEnglandPublicCount"])

        all_public = ntis_receiver.public_snapshot(document, False, now)
        self.assertEqual(
            ["incident", "roadworks"],
            [item["id"] for item in all_public["alerts"]],
        )
        self.assertEqual(2, all_public["trafficEnglandPublicCount"])

    def test_quiet_change_driven_source_retains_current_cache(self):
        document = {
            "updatedAt": "2026-07-03T12:00:00+00:00",
            "currentRecordCount": 1,
            "alerts": [{
                "id": "retained",
                "trafficEnglandVisible": True,
                "trafficEnglandUnplanned": True,
            }],
        }
        result = ntis_receiver.public_snapshot(
            document,
            True,
            ntis_receiver.parse_iso_time("2026-07-03T12:11:00Z"),
        )
        self.assertFalse(result["sourceStale"])
        self.assertTrue(result["sourceQuiet"])
        self.assertEqual(["retained"], [item["id"] for item in result["alerts"]])
        self.assertEqual(1, result["currentRecordCount"])

    def test_source_receive_time_governs_freshness_not_snapshot_build_time(self):
        result = ntis_receiver.public_snapshot({
            "updatedAt": "2026-07-03T12:10:30+00:00",
            "sourceUpdatedAt": "2026-07-03T12:00:00+00:00",
            "alerts": [{
                "id": "stale-source",
                "trafficEnglandVisible": True,
                "trafficEnglandUnplanned": True,
            }],
        }, True, ntis_receiver.parse_iso_time("2026-07-03T12:11:00Z"))
        self.assertFalse(result["sourceStale"])
        self.assertTrue(result["sourceQuiet"])
        self.assertEqual("2026-07-03T12:00:00+00:00", result["sourceUpdatedAt"])
        self.assertEqual(["stale-source"], [item["id"] for item in result["alerts"]])

    def test_legacy_full_refresh_latch_does_not_block_a_fresh_source(self):
        result = ntis_receiver.public_snapshot({
            "updatedAt": "2026-07-03T12:10:00+00:00",
            "fullRefreshRequired": True,
            "alerts": [{
                "id": "untrusted",
                "trafficEnglandVisible": True,
                "trafficEnglandUnplanned": True,
            }],
        }, True, ntis_receiver.parse_iso_time("2026-07-03T12:11:00Z"))
        self.assertFalse(result["sourceStale"])
        self.assertEqual(["untrusted"], [item["id"] for item in result["alerts"]])


class TrafficEnglandMigrationTests(unittest.TestCase):
    def test_full_refresh_preserves_only_concurrent_updates_newer_than_refresh(self):
        old_data_dir = ntis_receiver.DATA_DIR
        root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, root, True)
        try:
            ntis_receiver.DATA_DIR = root
            ntis_receiver.initialise_database()
            processor = ntis_receiver.NtisEventProcessor(StaticResolver())
            with ntis_receiver.open_database() as db:
                ntis_receiver.metadata_set(db, "refresh_in_progress", "1")
                ntis_receiver.metadata_set(db, "refresh_generation", "2")
                ntis_receiver.metadata_set(
                    db, "refresh_publication_time", "2026-07-03T12:00:00Z"
                )
                for record_id, version_time in (
                        ("older-absent", "2026-07-03T11:59:00Z"),
                        ("newer-concurrent", "2026-07-03T12:01:00Z")):
                    db.execute(
                        "INSERT INTO event_state("
                        "record_id, version, version_time, situation_id, "
                        "refresh_generation, received_at, ephemeral_key, alert_json"
                        ") VALUES (?, 1, ?, 's', 1, '', '', '{}')",
                        (record_id, version_time),
                    )
                self.assertTrue(processor._finalise_refresh_if_idle(db, force=True))
                rows = db.execute(
                    "SELECT record_id, refresh_generation FROM event_state"
                ).fetchall()
            self.assertEqual([("newer-concurrent", 2)], rows)
        finally:
            ntis_receiver.DATA_DIR = old_data_dir
            gc.collect()

    def test_database_context_closes_connection(self):
        old_data_dir = ntis_receiver.DATA_DIR
        root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, root, True)
        try:
            ntis_receiver.DATA_DIR = root
            root.mkdir(parents=True, exist_ok=True)
            with ntis_receiver.open_database() as db:
                db.execute("SELECT 1").fetchone()
            with self.assertRaises(sqlite3.ProgrammingError):
                db.execute("SELECT 1")
        finally:
            ntis_receiver.DATA_DIR = old_data_dir

    def test_startup_uses_last_source_receive_time_without_a_permanent_latch(self):
        old_data_dir = ntis_receiver.DATA_DIR
        old_snapshot_path = ntis_receiver.SNAPSHOT_PATH
        root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, root, True)
        try:
            ntis_receiver.DATA_DIR = root
            ntis_receiver.SNAPSHOT_PATH = root / "current" / "events.json"
            ntis_receiver.initialise_database()
            with ntis_receiver.open_database() as db:
                db.execute(
                    """
                    INSERT INTO messages(
                        feed, received_at, path, metadata_path, content_type,
                        content_encoding, size_bytes, sha256, processed_at
                    ) VALUES('event', '2000-01-01T00:00:00+00:00', 'payload',
                             'meta', 'xml', '', 1, 'startup-hash', 'done')
                    """
                )
                db.execute(
                    "DELETE FROM processor_metadata WHERE key = 'last_event_received_at'"
                )
            ntis_receiver.write_json_document(ntis_receiver.SNAPSHOT_PATH, {
                "updatedAt": "2000-01-02T00:00:00+00:00",
                "alerts": [{"id": "legacy"}],
            })

            ntis_receiver.initialise_database()
            document = json.loads(
                ntis_receiver.SNAPSHOT_PATH.read_text(encoding="utf-8")
            )
            self.assertEqual(
                "2000-01-01T00:00:00+00:00", document["sourceUpdatedAt"]
            )
            self.assertNotIn("fullRefreshRequired", document)
            self.assertTrue(ntis_receiver.snapshot_is_stale(document))
            with ntis_receiver.open_database() as db:
                self.assertIsNone(db.execute(
                    "SELECT value FROM processor_metadata "
                    "WHERE key = 'full_refresh_required'"
                ).fetchone())
        finally:
            ntis_receiver.DATA_DIR = old_data_dir
            ntis_receiver.SNAPSHOT_PATH = old_snapshot_path

    def test_fused_congestion_freshness_is_clamped_and_persisted(self):
        old_data_dir = ntis_receiver.DATA_DIR
        root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, root, True)
        try:
            ntis_receiver.DATA_DIR = root
            ntis_receiver.initialise_database()
            processor = ntis_receiver.NtisEventProcessor(StaticResolver())

            self.assertEqual(120, processor.set_fused_congestion_max_age_seconds(30))
            self.assertEqual(120, processor.fused_congestion_max_age_seconds())
            processor = ntis_receiver.NtisEventProcessor(StaticResolver())
            self.assertEqual(120, processor.fused_congestion_max_age_seconds())

            self.assertEqual(600, processor.set_fused_congestion_max_age_seconds(900))
            processor = ntis_receiver.NtisEventProcessor(StaticResolver())
            self.assertEqual(600, processor.fused_congestion_max_age_seconds())
        finally:
            ntis_receiver.DATA_DIR = old_data_dir
            gc.collect()

    def test_legacy_cache_is_replayed_once_and_can_resume(self):
        old_data_dir = ntis_receiver.DATA_DIR
        old_snapshot_path = ntis_receiver.SNAPSHOT_PATH
        root = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, root, True)
        try:
            ntis_receiver.DATA_DIR = root
            ntis_receiver.SNAPSHOT_PATH = root / "current" / "events.json"
            self.assertFalse(ntis_receiver.initialise_database())

            database_path = root / "messages.sqlite3"
            payload_path = root / "legacy.xml"
            payload_path.write_text("<legacy/>", encoding="utf-8")
            with sqlite3.connect(database_path) as db:
                db.execute(
                    "DELETE FROM processor_metadata "
                    "WHERE key = 'traffic_england_schema_version'"
                )
                db.execute(
                    """
                    INSERT INTO messages(
                        feed, received_at, path, metadata_path, content_type,
                        content_encoding, size_bytes, sha256, processed_at
                    ) VALUES('event', 'now', ?, 'meta', 'xml', '', 9, 'hash', 'done')
                    """,
                    (str(payload_path),),
                )
                db.execute(
                    "INSERT INTO event_state(" 
                    "record_id, version, version_time, situation_id, "
                    "refresh_generation, received_at, ephemeral_key, alert_json" 
                    ") VALUES('old', 1, 'now', 's', 1, 'now', '', '{}')"
                )

            ntis_receiver.SNAPSHOT_PATH.parent.mkdir(parents=True)
            ntis_receiver.SNAPSHOT_PATH.write_text("{}", encoding="utf-8")
            self.assertTrue(ntis_receiver.initialise_database())
            self.assertFalse(ntis_receiver.SNAPSHOT_PATH.exists())
            with sqlite3.connect(database_path) as db:
                self.assertEqual(0, db.execute(
                    "SELECT COUNT(*) FROM event_state"
                ).fetchone()[0])
                self.assertIsNone(db.execute(
                    "SELECT processed_at FROM messages WHERE feed = 'event'"
                ).fetchone()[0])
                self.assertEqual("1", db.execute(
                    "SELECT value FROM processor_metadata "
                    "WHERE key = 'traffic_england_rebuild_pending'"
                ).fetchone()[0])

            # A restart during the replay must retain its progress rather than
            # deleting state and resetting every message a second time.
            with sqlite3.connect(database_path) as db:
                db.execute("UPDATE messages SET processed_at = 'partial'")
            self.assertTrue(ntis_receiver.initialise_database())
            with sqlite3.connect(database_path) as db:
                self.assertEqual("partial", db.execute(
                    "SELECT processed_at FROM messages WHERE feed = 'event'"
                ).fetchone()[0])
        finally:
            ntis_receiver.DATA_DIR = old_data_dir
            ntis_receiver.SNAPSHOT_PATH = old_snapshot_path
            gc.collect()


class PublicationStorageTests(unittest.TestCase):
    def setUp(self):
        self.directory = Path(self.enterContext(tempfile.TemporaryDirectory()))
        self.enterContext(mock.patch.object(ntis_receiver, "DATA_DIR", self.directory))
        self.enterContext(mock.patch.object(ntis_receiver, "SNAPSHOT_PATH", self.directory / "current" / "events.json"))
        self.enterContext(mock.patch.object(ntis_receiver, "PUBLICATION_CHUNK_BYTES", 32))
        ntis_receiver.initialise_database()
        self.processor = mock.Mock()
        self.server = ntis_receiver.ReceiverServer(
            ("127.0.0.1", 0), ntis_receiver.ReceiverHandler, self.processor
        )
        self.thread = threading.Thread(target=self.server.serve_forever, kwargs={"poll_interval": .01})
        self.thread.start()
        self.addCleanup(self.thread.join)
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)

    def post(self, body, feed="event", **headers):
        return self.request("POST", "/ntis/" + feed, body=body, headers=headers)

    def request(self, method, path, **kwargs):
        connection = http.client.HTTPConnection("127.0.0.1", self.server.server_port, timeout=5)
        try:
            connection.request(method, path, **kwargs)
            response = connection.getresponse()
            return response.status, response.read()
        finally:
            connection.close()

    def settings(self, payload=None):
        if payload is None:
            status, body = self.request("GET", "/internal/settings")
        else:
            status, body = self.request("POST", "/internal/settings", body=json.dumps(payload))
        return status, json.loads(body)

    def test_history_window_is_saved_without_clearing_publications(self):
        self.server.event_processor = ntis_receiver.NtisEventProcessor(StaticResolver())
        self.assertEqual(5, self.settings()[1]["historyDays"])
        self.assertEqual(200, self.post(b"retained publication", feed="network-model")[0])
        marker = self.directory / ntis_receiver.HISTORY_REQUEST_FILE

        for invalid in (0, -1, 2.5, True, "5", 2 ** 32):
            with self.subTest(value=invalid):
                self.assertEqual(400, self.settings({"historyDays": invalid})[0])
        self.assertEqual(400, self.settings({"historyDays": 4, "expireOlderHistory": "true"})[0])
        self.assertEqual(5, self.settings()[1]["historyDays"])
        self.assertFalse(marker.exists())

        self.assertEqual(200, self.settings({"historyDays": 4})[0])
        self.assertEqual(4, self.settings()[1]["historyDays"])
        self.assertFalse(marker.exists())

        status, body = self.settings({"fusedCongestionMaxAgeSeconds": 300})
        self.assertEqual(200, status)
        self.assertEqual(5, body["fusedCongestionMaxAgeMinutes"])
        self.assertEqual(4, body["historyDays"])

        with mock.patch.object(Path, "touch", side_effect=PermissionError("Fixture rejects marker")):
            with self.assertLogs(level="ERROR"):
                status, body = self.settings({"historyDays": 6, "expireOlderHistory": True})
        self.assertEqual(200, status)
        self.assertIs(body["cleanupQueued"], False)
        self.assertEqual(6, self.settings()[1]["historyDays"])
        self.assertFalse(marker.exists())

        for _ in range(2):
            status, body = self.settings({"historyDays": 4, "expireOlderHistory": True})
            self.assertEqual(202, status)
            self.assertIs(body["cleanupQueued"], True)
            self.assertTrue(marker.is_file())
        with ntis_receiver.open_database() as db:
            self.assertEqual(4, ntis_receiver.history_retention_days(db))
            self.assertEqual(1, db.execute("SELECT COUNT(*) FROM messages").fetchone()[0])

    def test_uploads_are_atomic_and_replay_alongside_legacy_files(self):
        published_at = ntis_receiver.utc_now().isoformat()
        record = ET.tostring(make_record())
        document = (
            f"<publication><feedType>Update</feedType><publicationTime>{published_at}</publicationTime>"
            "<situation id='storage-test'>"
        ).encode() + record + b"</situation></publication>"
        body = gzip.compress(document, mtime=0)
        headers = {"Content-Encoding": "gzip", "Content-Type": "application/xml"}
        self.assertEqual((200, b"OK\n"), self.post(body, **headers))
        self.assertEqual((200, b"OK\n"), self.post(body, **headers))
        self.processor.notify.assert_called_once_with()
        with ntis_receiver.open_database() as db:
            db.execute(
                "INSERT INTO network_resolution VALUES ('cache', 52, -1, 'M1', 'M1', 'Test link', 10, ?)",
                (published_at,),
            )
        self.assertEqual((200, b"OK\n"), self.post(b"network model", feed="network-model"))
        self.assertEqual((200, b"OK\n"), self.post(b"network model", feed="network-model"))
        self.processor.request_network_refresh.assert_called_once_with()
        self.assertFalse((self.directory / "incoming").exists())

        legacy = self.directory / "legacy.payload"
        legacy.write_bytes(b"<publication/>")
        with ntis_receiver.open_database() as db:
            row = db.execute(
                "SELECT path, metadata_path, body, metadata_json FROM messages "
                "JOIN message_payloads ON message_id=id WHERE feed='event'"
            ).fetchone()
            self.assertEqual(("", "", body), row[:3])
            metadata = json.loads(row[3])
            self.assertEqual(hashlib.sha256(body).hexdigest(), metadata["sha256"])
            self.assertEqual("gzip", metadata["contentEncoding"])
            self.assertEqual(1, db.execute("SELECT COUNT(*) FROM message_payloads").fetchone()[0])
            self.assertEqual(("",), db.execute("SELECT resolved_at FROM network_resolution").fetchone())
            db.execute(
                "INSERT INTO messages (feed, received_at, path, metadata_path, content_type, content_encoding, size_bytes, sha256) "
                "VALUES ('event', ?, ?, '', 'application/xml', '', 14, 'legacy')",
                (published_at, str(legacy)),
            )

        self.assertFalse(ntis_receiver.initialise_database())
        processor = ntis_receiver.NtisEventProcessor(StaticResolver())
        self.assertEqual(2, processor._process_pending())
        with ntis_receiver.open_database() as db:
            for (processed,) in db.execute("SELECT processed_at FROM messages WHERE feed='event'"):
                self.assertIsNotNone(ntis_receiver.parse_iso_time(processed))
            self.assertEqual(0, db.execute("SELECT COUNT(*) FROM message_payloads").fetchone()[0])
            self.assertEqual(3, db.execute("SELECT COUNT(*) FROM messages").fetchone()[0])
        self.assertTrue(legacy.exists())
        self.assertEqual((200, b"OK\n"), self.post(body, **headers))
        self.processor.notify.assert_called_once_with()

    def test_failed_event_retains_its_body_and_rolls_back_the_update(self):
        raw = b"<bad-publication>"
        self.assertEqual((200, b"OK\n"), self.post(raw))
        processor = ntis_receiver.NtisEventProcessor(StaticResolver())

        def fail_after_a_partial_write(db, *args):
            ntis_receiver.metadata_set(db, "last_event_received_at", "partial")
            raise ET.ParseError("invalid publication")

        with mock.patch.object(processor, "_apply_publication", side_effect=fail_after_a_partial_write):
            with self.assertLogs(level="ERROR"):
                self.assertEqual(1, processor._process_pending())
        with ntis_receiver.open_database() as db:
            self.assertEqual("", ntis_receiver.metadata_get(db, "last_event_received_at"))
            row = db.execute("SELECT processed_at, body FROM messages JOIN message_payloads ON id=message_id").fetchone()
            self.assertEqual(("ERROR: invalid publication", raw), row)

    def test_snapshot_recovers_after_a_committed_event_body_is_discarded(self):
        ntis_receiver.write_json_document(ntis_receiver.SNAPSHOT_PATH, {"alerts": [], "currentRecordCount": 0})
        published_at = ntis_receiver.utc_now().isoformat()
        raw = (
            f"<publication><feedType>Update</feedType><publicationTime>{published_at}</publicationTime>"
            "<situation id='recovery'>"
        ).encode() + ET.tostring(make_record()) + b"</situation></publication>"
        self.assertEqual((200, b"OK\n"), self.post(raw))
        processor = ntis_receiver.NtisEventProcessor(StaticResolver())
        with mock.patch.object(processor, "_write_snapshot", side_effect=OSError("interrupted before publication")):
            with self.assertRaisesRegex(OSError, "interrupted"):
                processor._process_pending()

        with ntis_receiver.open_database() as db:
            self.assertEqual(0, db.execute("SELECT COUNT(*) FROM message_payloads").fetchone()[0])
            self.assertEqual(("record-1",), db.execute("SELECT record_id FROM event_state").fetchone())
            self.assertEqual("1", ntis_receiver.metadata_get(db, ntis_receiver.SNAPSHOT_PENDING_KEY))
            received_at = ntis_receiver.metadata_get(db, "last_event_received_at")
            ntis_receiver.metadata_set(db, "traffic_england_schema_version", "previous-format")
        self.assertFalse(ntis_receiver.initialise_database())
        self.assertEqual(0, ntis_receiver.NtisEventProcessor(StaticResolver())._process_pending())
        snapshot = json.loads(ntis_receiver.SNAPSHOT_PATH.read_text(encoding="utf-8"))
        self.assertEqual(1, snapshot["currentRecordCount"])
        self.assertEqual(received_at, snapshot["sourceUpdatedAt"])
        with ntis_receiver.open_database() as db:
            self.assertFalse(ntis_receiver.metadata_get(db, ntis_receiver.SNAPSHOT_PENDING_KEY))

    def test_storage_reserves_file_slots_and_bytes(self):
        for slots, blocks in [(0, 2 ** 30), (20000, 0)]:
            with self.subTest(slots=slots, blocks=blocks), mock.patch.object(
                ntis_receiver.os, "statvfs", create=True,
                return_value=SimpleNamespace(f_bavail=blocks, f_frsize=4096, f_files=100000, f_favail=slots),
            ):
                self.assertEqual(503, self.post(b"publication")[0])
        with mock.patch.object(
            ntis_receiver, "require_publication_capacity",
            side_effect=[None, ntis_receiver.PublicationStorageUnavailable("Concurrent writes used the reserve")],
        ):
            self.assertEqual(503, self.post(b"publication")[0])
        self.processor.notify.assert_not_called()
        with ntis_receiver.open_database() as db:
            self.assertEqual(0, db.execute("SELECT COUNT(*) FROM messages").fetchone()[0])
            self.assertEqual(0, db.execute("SELECT COUNT(*) FROM message_payloads").fetchone()[0])

    def test_short_body_rolls_back_message_and_archive(self):
        metadata = {
            "feed": "event", "receivedAt": ntis_receiver.utc_now().isoformat(),
            "contentType": "application/xml", "contentEncoding": "", "sizeBytes": 64, "sha256": "test",
        }
        with self.assertRaises(EOFError):
            ntis_receiver.store_publication(io.BytesIO(b"partial"), metadata)
        with ntis_receiver.open_database() as db:
            self.assertEqual(0, db.execute("SELECT COUNT(*) FROM messages").fetchone()[0])
            self.assertEqual(0, db.execute("SELECT COUNT(*) FROM message_payloads").fetchone()[0])


class HistoryRetentionTests(unittest.TestCase):
    def setUp(self):
        self.root = Path(self.enterContext(tempfile.TemporaryDirectory())).resolve()
        self.snapshot = self.root / "current" / "events.json"
        self.enterContext(mock.patch.multiple(ntis_receiver, DATA_DIR=self.root, SNAPSHOT_PATH=self.snapshot))
        self.enterContext(mock.patch.object(ntis_history, "BATCH_ROWS", 2))
        ntis_receiver.initialise_database()
        now = datetime(2026, 11, 16, 16, 5, tzinfo=timezone.utc)
        self.cutoff = ntis_history.history_cutoff(now, 30)
        self.assertEqual("2026-10-17T00:00:00+00:00", self.cutoff.isoformat())

    def add_message(self, db, name, received, feed="event", processed=None, path=""):
        cursor = db.execute(
            "INSERT INTO messages (feed, received_at, path, metadata_path, content_type, "
            "content_encoding, size_bytes, sha256, processed_at) VALUES (?, ?, ?, '', 'xml', '', 3, ?, ?)",
            (feed, received, path, name, processed),
        )
        if not path:
            db.execute(
                "INSERT INTO message_payloads (message_id, metadata_json, body) VALUES (?, '{}', ?)",
                (cursor.lastrowid, b"xml"),
            )

    def test_daily_job_uses_saved_window_and_claims_cleanup_request(self):
        now = datetime(2026, 11, 16, 16, 5, tzinfo=timezone.utc)
        with ntis_receiver.open_database() as db:
            ntis_receiver.metadata_set(db, ntis_receiver.HISTORY_RETENTION_DAYS_KEY, 4)
            self.add_message(db, "older", "2026-11-11T12:00:00+00:00", feed="network-model")
            self.add_message(db, "current", "2026-11-12T00:00:00+00:00", feed="network-model")
        marker = self.root / ntis_receiver.HISTORY_REQUEST_FILE
        marker.touch()

        with mock.patch.object(ntis_receiver, "utc_now", return_value=now), mock.patch.object(
            ntis_history.os, "geteuid", return_value=0, create=True
        ), mock.patch("builtins.print") as output:
            with mock.patch.object(sys, "argv", ["ntis_history.py", "--days", "30"]):
                ntis_history.main()
            output.assert_any_call("Preview: 0 feed records are eligible before 2026-10-17 UTC.")
            self.assertTrue(marker.exists())
            with mock.patch.object(sys, "argv", ["ntis_history.py", "--apply"]):
                ntis_history.main()
            output.assert_any_call("Expired 1 feed records received before 2026-11-12 UTC.", flush=True)

        self.assertFalse(marker.exists())
        with ntis_receiver.open_database() as db:
            self.assertEqual([("current",)], db.execute("SELECT sha256 FROM messages").fetchall())

    def test_maintenance_discards_completed_bodies_and_keeps_recent_failures(self):
        recent = "2026-11-16T10:00:00+00:00"
        old = "2026-10-16T10:00:00+00:00"
        legacy = self.root / "incoming" / "event" / "2026" / "11"
        completed_path = (legacy / "14" / "completed.xml").as_posix()
        failed_path = (legacy / "15" / "failed.xml").as_posix()
        with ntis_receiver.open_database() as db:
            self.add_message(db, "completed", recent, processed=recent)
            self.add_message(db, "recent-error", recent, processed="ERROR: malformed XML")
            self.add_message(db, "old-error", old, processed="ERROR: malformed XML")
            self.add_message(db, "pending", old)
            self.add_message(db, "completed-file", recent, processed=recent, path=completed_path)
            self.add_message(db, "error-file", recent, processed="ERROR: malformed XML", path=failed_path)

        with ntis_receiver.open_database() as db:
            self.assertEqual(1, ntis_history.expire_publications(db, self.cutoff))
            self.assertEqual(1, ntis_history.discard_processed_payloads(db))
            self.assertEqual(0, ntis_history.discard_processed_payloads(db))
            self.assertEqual(
                [("recent-error",), ("pending",)],
                db.execute("SELECT sha256 FROM messages JOIN message_payloads ON id=message_id ORDER BY id").fetchall(),
            )
            self.assertIsNotNone(db.execute("SELECT sha256 FROM messages WHERE sha256='completed'").fetchone())
            self.assertEqual({("event", date(2026, 11, 15))}, ntis_history.protected_file_days(db, self.root))

    def test_expiry_keeps_pending_and_active_data_through_an_upgrade(self):
        old = "2026-10-01T12:00:00+00:00"
        pending_path = self.root / "incoming" / "event" / "2026" / "10" / "01" / "older.payload"
        with ntis_receiver.open_database() as db:
            self.add_message(db, "processed", old, processed=old)
            self.add_message(db, "pending", old, path=pending_path.as_posix())
            self.add_message(db, "network", old, feed="network-model")
            self.add_message(db, "boundary", self.cutoff.isoformat())
            db.execute(
                "INSERT INTO event_state (record_id, version, version_time, situation_id, "
                "refresh_generation, received_at, alert_json) VALUES ('long-running', 1, ?, 'incident', 1, ?, '{}')",
                (old, old),
            )
        ntis_receiver.write_json_document(self.snapshot, {"alerts": [{"id": "long-running"}]})
        with ntis_receiver.open_database() as db:
            self.assertEqual(2, ntis_history.expire_publications(db, self.cutoff))
            self.assertEqual(0, ntis_history.expire_publications(db, self.cutoff))
            names = db.execute("SELECT sha256 FROM messages ORDER BY id").fetchall()
            self.assertEqual([("pending",), ("boundary",)], names)
            self.assertEqual(1, db.execute("SELECT COUNT(*) FROM message_payloads").fetchone()[0])
            self.assertEqual({("event", date(2026, 10, 1))}, ntis_history.protected_file_days(db, self.root))
            self.assertEqual(self.cutoff.isoformat(), ntis_receiver.metadata_get(db, ntis_receiver.HISTORY_PRUNED_KEY))
            ntis_receiver.metadata_set(db, "traffic_england_schema_version", "previous-format")

        self.assertFalse(ntis_receiver.initialise_database())
        with ntis_receiver.open_database() as db:
            self.assertEqual(("long-running",), db.execute("SELECT record_id FROM event_state").fetchone())
            self.assertEqual([("pending", None), ("boundary", None)], db.execute(
                "SELECT sha256, processed_at FROM messages ORDER BY id"
            ).fetchall())
        self.assertEqual([{"id": "long-running"}], json.loads(self.snapshot.read_text())["alerts"])

    def test_expiry_waits_until_a_compatibility_replay_has_finished(self):
        with ntis_receiver.open_database() as db:
            received = "2026-10-01T12:00:00+00:00"
            self.add_message(db, "keep", received, processed=received)
            ntis_receiver.metadata_set(db, "traffic_england_rebuild_pending", "1")
        with ntis_receiver.open_database() as db:
            with self.assertRaisesRegex(RuntimeError, "settled traffic projection"):
                ntis_history.expire_publications(db, self.cutoff)
            self.assertEqual(1, db.execute("SELECT COUNT(*) FROM messages").fetchone()[0])

    def test_legacy_plan_keeps_folders_and_images_that_pending_or_failed_messages_need(self):
        raw = self.root / "incoming"
        for path in ("event/2026/09/03", "event/2026/09/04", "event/2026/10/01", "network-model/2026/09/01"):
            (raw / path).mkdir(parents=True)
        archive = self.root / "archives"
        archive.mkdir()
        for file in ("event-2026-09-04.squashfs", "event-2026-10.squashfs"):
            (archive / file).touch()
        protected = {("event", date(2026, 9, 3)), ("event", date(2026, 10, 20))}
        buckets = [bucket for bucket in ntis_history.legacy_buckets(self.root)
                   if bucket.unreferenced(protected)]
        self.assertEqual({"event/2026/09/04", "network-model/2026/09/01"},
                         {bucket.directory.relative_to(raw).as_posix() for bucket in buckets})
        loose = next(bucket for bucket in buckets if bucket.image is None)
        with mock.patch.object(ntis_history, "mounts", return_value=[{"target": str(loose.directory)}]):
            with self.assertRaisesRegex(RuntimeError, "mounted path"):
                ntis_history.expire_legacy(self.root, [loose])
        self.assertTrue(loose.directory.is_dir())
        with mock.patch.object(ntis_history, "mounts", return_value=[]):
            ntis_history.expire_legacy(self.root, [loose])
        self.assertFalse(loose.directory.exists())
        self.assertTrue((raw / "event/2026/09/03").exists())

    def test_only_the_exact_archive_mount_is_removed_from_fstab(self):
        day = date(2026, 9, 4)
        bucket = ntis_history.ArchiveBucket(
            PurePosixPath("/traffic/incoming/event/2026/09/04"), "event", day, day,
            PurePosixPath("/traffic/archives/event-2026-09-04.squashfs"),
        )
        original = "# host mounts\nUUID=root / ext4 defaults 0 1\n"
        own_entry = f"{bucket.image} {bucket.directory} squashfs ro,loop 0 0\n"
        self.assertEqual(original, ntis_history.without_archive_mount(original + own_entry, bucket))
        with self.assertRaisesRegex(RuntimeError, "Unexpected fstab"):
            ntis_history.without_archive_mount(original + f"/unrelated {bucket.directory} ext4 defaults 0 0\n", bucket)


if __name__ == "__main__":
    unittest.main()
