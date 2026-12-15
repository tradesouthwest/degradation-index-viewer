#!/usr/bin/env python3
"""
DegradationIndex.org — Monthly Satellite Telemetry Ingestion Pipeline
Queries US GHG Center STAC API, performs windowed COG reads over public S3
(via AWS_NO_SIGN_REQUEST=YES), and writes atomic JSON snapshots.
"""

import json
import logging
import os
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path

# Must be set before importing rasterio / GDAL so public S3 COGs work without AWS keys
os.environ["AWS_NO_SIGN_REQUEST"] = "YES"
os.environ["GDAL_DISABLE_READDIR_ON_OPEN"] = "EMPTY_DIR"
os.environ["CPL_VSIL_CURL_ALLOWED_EXTENSIONS"] = ".tif,.tiff,.vrt"

import numpy as np
import rasterio
from rasterio.warp import transform_bounds
from rasterio.windows import from_bounds
import requests

# ---------------------------------------------------------------------------
# Configuration
# ---------------------------------------------------------------------------

OUTPUT_JSON_PATH = Path(
    os.environ.get(
        "DEGRADATION_JSON_PATH",
        "/home/qkobcfli/domains/degradationindex.org/public_html/wp-content/uploads/degradation-index/top_cities_degradation.json",
    )
)

US_GHG_STAC_URL = "https://earth.gov/ghgcenter/api/stac"
REQUEST_TIMEOUT = 30
USER_AGENT = "DegradationIndex-TelemetryBot/1.0 (+https://degradationindex.org)"

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    datefmt="%Y-%m-%dT%H:%M:%SZ",
)
log = logging.getLogger("degradation_ingest")

# ---------------------------------------------------------------------------
# Curated Crisis-Zone Definitions (Immutable Reference Bounding Boxes)
# ---------------------------------------------------------------------------

HOTSPOT_SPECS = [
    {
        "id": "permian-basin-usa",
        "name": "Permian Basin",
        "country": "USA",
        "driver_slug": "energy-extraction",
        "driver_label": "Energy Extraction",
        "metric_unit": "kt CH4 / mo",
        "source_name": "US GHG Center (STAC)",
        "sensor": "EMIT / TROPOMI",
        "bbox": [-105.0, 31.0, -101.0, 34.0],
        "catalog_url": "https://earth.gov/ghgcenter",
        "collections": [
            "epa-ch4emission-yeargrid-v2express",
            "gosat-based-wetland-ch4-emissions",
        ],
        "preferred_assets": ["ch4-emissions", "cog_default", "data"],
        "reducer": "sum",
        "scale_factor": 1.0,
        "notes": "Point-source and basin-wide methane flux across Delaware and Midland sub-basins.",
    },
    {
        "id": "mato-grosso-bra",
        "name": "Mato Grosso",
        "country": "Brazil",
        "driver_slug": "cattle-methane",
        "driver_label": "Cattle / Methane",
        "metric_unit": "g CH4 / m2 / mo",
        "source_name": "US GHG Center / GOSAT",
        "sensor": "GOSAT / EMIT",
        "bbox": [-61.5, -18.0, -50.5, -9.0],
        "catalog_url": "https://earth.gov/ghgcenter",
        "collections": [
            "gosat-based-wetland-ch4-emissions",
            "micasa-carbonflux-monthgrid-v1",
        ],
        "preferred_assets": ["wetland-ch4-emissions", "ch4-emissions", "npp", "cog_default"],
        "reducer": "mean",
        "scale_factor": 1.0,
        "notes": "Regional methane and biogenic carbon flux correlated with pastureland and agricultural frontier activity.",
    },
    {
        "id": "riau-province-idn",
        "name": "Riau Province",
        "country": "Indonesia",
        "driver_slug": "palm-deforestation",
        "driver_label": "Palm Oil / Forest",
        "metric_unit": "g C / m2 / mo",
        "source_name": "CASA-GFED / NASA",
        "sensor": "MODIS / CASA-GFED",
        "bbox": [100.0, -1.0, 103.5, 3.0],
        "catalog_url": "https://earth.gov/ghgcenter",
        "collections": [
            "casagfed-carbonflux-monthgrid-v3",
            "micasa-carbonflux-monthgrid-v1",
        ],
        "preferred_assets": ["rh", "nee", "npp", "cog_default"],
        "reducer": "sum",
        "scale_factor": 1.0,
        "notes": "Peatland canopy disturbance and heterotrophic carbon flux tracked across coastal concessions.",
    },
    {
        "id": "shanxi-province-chn",
        "name": "Shanxi Province",
        "country": "China",
        "driver_slug": "industrial-coal",
        "driver_label": "Industrial Coal",
        "metric_unit": "kt CO2 / mo",
        "source_name": "ODIAC / Vulcan",
        "sensor": "OCO-2 / VIIRS Nightlights",
        "bbox": [110.0, 34.5, 114.5, 40.5],
        "catalog_url": "https://db.cger.nies.go.jp/dataset/ODIAC/",
        "collections": [
            "odiac-ffco2-monthgrid-v2023",
            "vulcan-ffco2-yeargrid-v4",
        ],
        "preferred_assets": ["co2-emissions", "cog_default", "data"],
        "reducer": "sum",
        "scale_factor": 0.001,
        "notes": "Fossil-fuel CO2 combustion density across northern thermal coal and heavy industrial corridors.",
    },
]


def build_http_session() -> requests.Session:
    session = requests.Session()
    session.headers.update(
        {
            "User-Agent": USER_AGENT,
            "Accept": "application/geo+json, application/json",
        }
    )
    return session


def search_latest_stac_item(session: requests.Session, collections: list, bbox: list):
    search_url = f"{US_GHG_STAC_URL}/search"
    for collection_id in collections:
        payload = {
            "collections": [collection_id],
            "bbox": bbox,
            "limit": 5,
        }
        try:
            resp = session.post(search_url, json=payload, timeout=REQUEST_TIMEOUT)
            resp.raise_for_status()
            features = resp.json().get("features", [])
            if features:
                features.sort(
                    key=lambda f: f.get("properties", {}).get("datetime", ""),
                    reverse=True,
                )
                matched = features[0]
                log.info(
                    "Matched STAC item '%s' in collection '%s'",
                    matched.get("id"),
                    collection_id,
                )
                return matched
        except Exception as exc:
            log.warning("STAC search failed for '%s': %s", collection_id, exc)
    return None


def resolve_cog_href(stac_item: dict, preferred_assets: list):
    assets = stac_item.get("assets", {})
    for key in preferred_assets:
        asset = assets.get(key)
        if asset and asset.get("href", "").lower().endswith((".tif", ".tiff")):
            return asset["href"]

    # Fallback: pick any GeoTIFF asset in the item (excluding rendered preview PNGs)
    for key, asset in assets.items():
        href = asset.get("href", "")
        if href.lower().endswith((".tif", ".tiff")) and "rendered" not in key.lower():
            log.info("Using discovered COG asset '%s' -> %s", key, href)
            return href
    return None


def read_cog_window_metric(cog_href: str, bbox: list, reducer: str, scale_factor: float):
    gdal_env = {
        "AWS_NO_SIGN_REQUEST": "YES",
        "GDAL_DISABLE_READDIR_ON_OPEN": "EMPTY_DIR",
        "CPL_VSIL_CURL_ALLOWED_EXTENSIONS": ".tif,.tiff,.vrt",
    }
    try:
        with rasterio.Env(**gdal_env):
            with rasterio.open(cog_href) as src:
                if src.crs and str(src.crs).upper() != "EPSG:4326":
                    left, bottom, right, top = transform_bounds("EPSG:4326", src.crs, *bbox)
                else:
                    left, bottom, right, top = bbox

                window = from_bounds(left, bottom, right, top, src.transform)
                data = src.read(1, window=window, masked=True)

                if data.size == 0 or np.ma.count(data) == 0:
                    log.warning("Empty/all-masked raster window for %s", cog_href)
                    return None

                valid = data.compressed().astype(np.float64)
                valid = valid[np.isfinite(valid)]
                if valid.size == 0:
                    return None

                raw_val = float(np.sum(valid)) if reducer == "sum" else float(np.mean(valid))
                return round(raw_val * scale_factor, 1)
    except Exception as exc:
        log.warning("COG windowed read failed for %s: %s", cog_href, exc)
        return None


def load_previous_snapshot(path: Path) -> dict:
    if not path.exists() or path.is_dir():
        return {}
    try:
        with path.open("r", encoding="utf-8") as f:
            payload = json.load(f)
        return {
            row["id"]: row
            for row in payload.get("hotspots", [])
            if isinstance(row, dict) and "id" in row
        }
    except Exception as exc:
        log.warning("Could not read previous JSON snapshot (%s): %s", path, exc)
        return {}


def compute_next_first_of_month(now_utc: datetime) -> str:
    if now_utc.month == 12:
        nxt = datetime(now_utc.year + 1, 1, 1, 0, 0, 0, tzinfo=timezone.utc)
    else:
        nxt = datetime(now_utc.year, now_utc.month + 1, 1, 0, 0, 0, tzinfo=timezone.utc)
    return nxt.strftime("%Y-%m-%dT%H:%M:%SZ")


def classify_severity(delta_pct: float) -> str:
    if delta_pct >= 5.0:
        return "critical"
    if delta_pct >= 2.0:
        return "high"
    if delta_pct >= 0.0:
        return "elevated"
    return "moderating"


def atomic_write_json(target_path: Path, payload: dict) -> None:
    target_path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(
        prefix=".tmp_degradation_", suffix=".json", dir=str(target_path.parent)
    )
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as tmp_file:
            json.dump(payload, tmp_file, indent=2, ensure_ascii=False)
            tmp_file.write("\n")
        os.chmod(tmp_name, 0o644)
        os.replace(tmp_name, str(target_path))
        log.info("Atomically updated %s", target_path)
    except Exception:
        if os.path.exists(tmp_name):
            os.remove(tmp_name)
        raise


def run_pipeline() -> int:
    now_utc = datetime.now(timezone.utc)
    session = build_http_session()
    previous_by_id = load_previous_snapshot(OUTPUT_JSON_PATH)
    processed_hotspots = []

    for spec in HOTSPOT_SPECS:
        hid = spec["id"]
        prev = previous_by_id.get(hid, {})
        prev_val = prev.get("metric_value")
        prev_history = list(prev.get("history_12m", []))

        log.info("Processing hotspot: %s (%s)", spec["name"], hid)
        stac_item = search_latest_stac_item(session, spec["collections"], spec["bbox"])

        new_val = None
        item_catalog_url = spec["catalog_url"]

        if stac_item:
            for link in stac_item.get("links", []):
                if link.get("rel") == "self" and link.get("href"):
                    item_catalog_url = link["href"]
                    break

            cog_href = resolve_cog_href(stac_item, spec["preferred_assets"])
            if cog_href:
                new_val = read_cog_window_metric(
                    cog_href,
                    spec["bbox"],
                    spec["reducer"],
                    spec["scale_factor"],
                )

        if new_val is None:
            if prev_val is not None:
                log.warning("Retaining cached baseline (%.2f) for %s", prev_val, hid)
                new_val = float(prev_val)
                delta_pct = float(prev.get("delta_30d_pct", 0.0))
                history_12m = prev_history if prev_history else [new_val]
            else:
                log.error("No live data and no cached baseline for %s; skipping.", hid)
                continue
        else:
            if prev_val and float(prev_val) != 0.0:
                delta_pct = round(
                    ((new_val - float(prev_val)) / abs(float(prev_val))) * 100.0, 1
                )
            else:
                delta_pct = 0.0
            history_12m = (prev_history + [new_val])[-12:]

        processed_hotspots.append(
            {
                "id": hid,
                "name": spec["name"],
                "country": spec["country"],
                "driver_slug": spec["driver_slug"],
                "driver_label": spec["driver_label"],
                "metric_value": new_val,
                "metric_unit": spec["metric_unit"],
                "delta_30d_pct": delta_pct,
                "severity": classify_severity(delta_pct),
                "source_name": spec["source_name"],
                "sensor": spec["sensor"],
                "bbox": spec["bbox"],
                "catalog_url": item_catalog_url,
                "history_12m": history_12m,
                "notes": spec["notes"],
            }
        )

    if not processed_hotspots:
        log.error("Pipeline aborted: zero hotspots processed.")
        return 1

    processed_hotspots.sort(key=lambda r: r["delta_30d_pct"], reverse=True)
    for idx, row in enumerate(processed_hotspots, start=1):
        row["rank"] = idx

    output_payload = {
        "schema_version": "1.0",
        "generated_at": now_utc.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "next_scheduled": compute_next_first_of_month(now_utc),
        "hotspots": processed_hotspots,
    }

    atomic_write_json(OUTPUT_JSON_PATH, output_payload)
    return 0


if __name__ == "__main__":
    sys.exit(run_pipeline())