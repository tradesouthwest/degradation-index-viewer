/home/<cpanel_user>/degradation_pipeline/
├── venv/                         # Isolated Python 3.10+ virtual environment
├── requirements.txt              # Minimal dependencies
├── ingest_telemetry.py           # Main monthly STAC + raster extraction script
└── logs/
    └── cron.log                  # Monthly execution & audit log

## 1. Create the Virtual Environment & Install Dependencies (via cPanel Terminal or SSH):

mkdir -p ~/degradation_pipeline/logs
cd ~/degradation_pipeline
python3 -m venv venv
source venv/bin/activate
pip install --upgrade pip
pip install -r requirements.txt
chmod +x ingest_telemetry.py

## 2. Run a Manual Smoke Test:

~/degradation_pipeline/venv/bin/python ~/degradation_pipeline/ingest_telemetry.py

Verify that ~/public_html/wp-content/uploads/degradation-index/top_cities_degradation.json updates cleanly and renders immediately in your [degradation_index] ClassicPress table.

## 3. Configure the Monthly Cron Job in cPanel (Advanced → Cron Jobs):

    Minute: 0

    Hour: 0

    Day: 1

    Month: *

    Weekday: *

    BASH Command: /home/<cpanel_user>/degradation_pipeline/venv/bin/python /home/<cpanel_user>/degradation_pipeline/ingest_telemetry.py >> /home/<cpanel_user>/degradation_pipeline/logs/cron.log 2>&1

## Important Operational Notes

NASA Earthdata Bearer Token (For Restricted LPCLOUD Granules): While the US GHG Center STAC API (earth.gov/ghgcenter/api/stac) allows unauthenticated STAC metadata search and public S3/HTTPS COG range reads, certain NASA Earthdata LPCLOUD MODIS rasters require a free Earthdata Login bearer token (EDL_TOKEN) if rasterio accesses protected DAAC endpoints directly. If you add an EDL_TOKEN environment variable in cPanel, we can pass "Authorization": f"Bearer {token}" into GDAL_HTTP_HEADERS inside env_opts.Unit Calibration: Because different upstream STAC collections store pixel fluxes in slightly different raw units (e.g., $\text{kg CH}_4/\text{m}^2/\text{s}$ vs. $\text{metric tons/km}^2/\text{month}$), run one test pass and inspect the console output for each of the four collections so we can apply exact unit-conversion multipliers (kg_to_kt, seconds-per-month) if any collection returns raw per-second flux densities.

rm -rf venv
python3 -m venv --without-pip venv
source venv/bin/activate
curl -sS https://bootstrap.pypa.io/get-pip.py -o get-pip.py
python get-pip.py
rm -f get-pip.py
pip install -r requirements.txt

cd ~/degradation_pipeline
rm -rf venv
/opt/alt/python311/bin/python3 -m venv venv
./venv/bin/pip install --upgrade pip
./venv/bin/pip install -r requirements.txt

head -n 25 ~/public_html/wp-content/uploads/degradation-index/top_cities_degradation.json

/home/qkobcfli/domains/leadspilot.com/public_html/uploads

## Final Production Checklist

    Schedule the Monthly Cron Job in cPanel
    Create the log directory and register the monthly cron job (0 0 1 * * — 1st of every month at 00:00 UTC, matching next_scheduled: "2027-01-01T00:00:00Z")
    :
mkdir -p /home/qkobcfli/degradation_pipeline/logs
/home/qkobcfli/degradation_pipeline/venv/bin/python /home/qkobcfli/degradation_pipeline/ingest_telemetry.py >> /home/qkobcfli/degradation_pipeline/logs/cron.log 2>&1

Tighten Mato Grosso Methane Collection (Optional): If you want Mato Grosso (mato-grosso-bra) reporting pure methane emissions (kt CH4 / mo) rather than micasa-carbonflux-monthgrid-v1, prioritize gosat-based-wetland-ch4-emissions or lpjeosim-wetlandch4-monthgrid-v2 in HOTSPOT_SPECS.

## 3. Quick Verification Checklist

    Frontend Render: Visit [https://degradationindex.org/faq/](https://degradationindex.org/faq/) and confirm all 4 category sections and 12 seeded questions open/close smoothly and respond to the search filter
    .

    Rich Results / Schema Validation: View page source on /faq/ (or run it through Google's Rich Results Test) to confirm a single valid "@type": "FAQPage" JSON-LD block is present
    .

    Cross-Linking: Check that the Download Raw JSON link inside the Resources FAQ points cleanly to /wp-content/uploads/degradation-index/top_cities_degradation.json
    .