# SitePortableBackup for Matomo

[![License](https://img.shields.io/badge/license-GPL%20v3%2B-blue.svg)](https://www.gnu.org/licenses/gpl-3.0.html)
[![Matomo](https://img.shields.io/badge/matomo-4.x%20%7C%205.x%20%7C%206.x-orange.svg)](https://matomo.org)
[![PHP](https://img.shields.io/badge/php-%3E%3D7.2.5-8892BF.svg)](https://www.php.net/)

A powerful Matomo plugin that enables complete site migration with all historical raw data. Export and import entire websites including visits, actions, conversions, goals, and all tracking data between different Matomo installations.

## 🎯 Features

- **Complete Raw Data Export**: Exports all tracking data from a single site
  - All visits (`log_visit`)
  - All pageviews, events, downloads, outlinks (`log_link_visit_action`)
  - All conversions and e-commerce orders (`log_conversion`, `log_conversion_item`)
  - Goals configuration
  - Site URLs
  - Custom Dimensions (if plugin is active)
  - Relevant action entries (`log_action`)

- **Smart Import System**:
  - Create new sites or import into existing ones
  - Automatic ID remapping for auto-increment fields
  - Deduplication of identical `log_action` entries
  - Transaction-based import (rollback on errors)
  - No data overwriting - only additions

- **Performance Optimized**:
  - Streaming export to handle large datasets
  - Memory-efficient chunked processing
  - Progress tracking for long-running operations
  - Timeout protection for PHP execution
  - Optional gzip compression (`.jsonl.gz`)
  - Console commands for exports that should not depend on a browser

- **Date range exports**:
  - Optional start and end date in the site's timezone
  - Limits visits and the actions that belong to them
  - Site configuration (goals, URLs, custom dimensions) is still included in full

- **Data Integrity**:
  - JSONL (JSON Lines) format for reliability
  - UTF-8 encoding with automatic sanitization
  - Error handling with detailed logging
  - CSRF protection for all operations

## 📋 Requirements

- Matomo 4.x, 5.x or 6.x
- PHP >= 7.2.5 (Matomo 6 itself requires PHP 8.1 or newer)
- **Superuser access** (required for import operations)
- Admin access to the sites you want to export
- Sufficient disk space for backup files
- Adequate PHP memory limit (512MB+ recommended for large sites)

## 🚀 Installation

### Method 1: Via Matomo Marketplace
*Coming soon.* The Marketplace does not accept one release that declares both Matomo 5 and Matomo 6. This GitHub version is the build that runs on 4.x, 5.x and 6.x. A Marketplace release would need a separate package per major version.

### Method 2: Manual Installation

1. Download the latest release from [GitHub Releases](https://github.com/withvision/SitePortableBackup/releases)
2. Extract the archive to your Matomo `plugins/` directory
3. The folder structure should look like: `matomo/plugins/SitePortableBackup/`
4. Navigate to **Administration > Platform > Plugins** in your Matomo interface
5. Find "SitePortableBackup" and click **Activate**

### Method 3: Git Clone

```bash
cd /path/to/matomo/plugins/
git clone https://github.com/withvision/SitePortableBackup.git
```

Then activate the plugin via the Matomo admin interface.

## 📖 Usage

### Accessing the Plugin

After activation, the plugin is accessible via:
**Administration > Platform > Site Backup**

### Exporting Site Data

![Export Screenshot](Screenshot-matomo-SitePortableBackup_Export.jpg)

1. Navigate to **Site Backup** in the admin menu
2. In the **"Daten Exportieren"** section:
   - Select the site you want to export from the dropdown
   - Optionally limit the export to a date range (site timezone, end date included)
   - Optionally download a gzip file (`.jsonl.gz`)
   - Click **"Export starten"**
3. A new browser tab will open and the download will start automatically
4. Save the `.jsonl` or `.jsonl.gz` file to a secure location

**Export Duration:**
- Small sites (<10,000 visits): Few seconds
- Medium sites (10,000-100,000 visits): 1-5 minutes
- Large sites (>100,000 visits): 5+ minutes

### Importing Site Data

![Import Screenshot](Screenshot-matomo-SitePortableBackup_Import.jpg)

1. Navigate to **Site Backup** in the admin menu
2. In the **"Daten Importieren"** section:
   - Click **"Choose File"** and select your `.jsonl` or `.jsonl.gz` backup file
   - Choose import mode:
     - **"Neue Site erstellen"** (Recommended): Creates a new site with the backup data
     - **"In bestehende Site importieren"**: Adds data to an existing site (no overwriting)
   - If importing to existing site, select the target site from the dropdown
3. Click **"Import starten"**
4. Wait for the import to complete (do not close the browser window!)
5. After successful import, rebuild the archives

**Important:** The imported data won't appear in reports until archives are regenerated!

### Command line

Large sites are more reliable from the Matomo console. Run the commands in the Matomo root. The console already runs with superuser rights.

```bash
php console siteportablebackup:export --idsite=1 --output=/backups/site-1.jsonl.gz --gzip
php console siteportablebackup:export --idsite=1 --from=2024-01-01 --to=2024-01-31 --output=/backups/site-1-january.jsonl.gz
php console siteportablebackup:import --file=/backups/site-1.jsonl.gz
php console siteportablebackup:import --file=/backups/site-1.jsonl.gz --idsite=5
```

`--from` and `--to` use the site timezone. The end date is included. Omit both to export every visit. A path ending in `.gz` is written and read as gzip even without `--gzip`. `--idsite` on import adds the rows to that site. Without it, a new site is created.

Importing the same date range again adds the visits a second time. Several sites can be exported from a shell loop:

```bash
for id in 1 2 3; do
  php console siteportablebackup:export --idsite="$id" --gzip --output="/backups/site-${id}.jsonl.gz"
done
```

### Regenerating Archives After Import

After a successful import, you must regenerate the statistical reports:

#### Option 1: Command Line (Recommended)
```bash
php /path/to/matomo/console core:archive --url="https://your-matomo-url.tld"
```

#### Option 2: Via Web Interface
Navigate to: **Administration > System > General Settings > Archives**

Click on **"Re-process all reports"** or wait for the scheduled cron job to run.

## ⚠️ Important Notes & Warnings

### Before Export
- Ensure you have sufficient disk space for the backup file
- Large sites can produce backup files of several gigabytes
- The export contains **all raw data** - handle backup files securely
- Backup files contain visitor data - follow GDPR/privacy regulations

### During Export/Import
- **Do not close the browser window** during import operations
- Ensure stable internet connection for large files
- Monitor PHP memory and execution time limits
- Large imports can take several minutes

### After Import
- **Archives must be regenerated** for data to appear in reports
- Check import success messages carefully
- Verify data integrity in the target installation
- Original site IDs will be different in the new installation

### Not Included in Export
The following data is **NOT** exported:
- Archived reports (`archive_*` tables)
- User permissions and access rights
- Personal segments and dashboards
- Annotations
- Plugin-specific custom tables (unless specifically supported)

## 🔧 Technical Details

### File Format: JSONL (JSON Lines)

Each line in the backup file is a complete JSON object:
```json
{"type":"metadata","data":{...}}
{"type":"site_url","data":{...}}
{"type":"goal","data":{...}}
{"type":"log_action","original_id":123,"data":{...}}
{"type":"visit","original_id":456,"data":{...}}
{"type":"log_link_visit_action","visit_original_id":456,"data":{...}}
```

### Database Tables Included

| Table | Purpose | Notes |
|-------|---------|-------|
| `log_visit` | All visits | Complete visitor sessions |
| `log_link_visit_action` | Pageviews, Events, Downloads | All user actions |
| `log_conversion` | Goals, E-commerce | All conversions |
| `log_conversion_item` | E-commerce products | Shopping cart items |
| `log_action` | URLs, Titles, Event names | Deduplicated on import |
| `goal` | Goal definitions | Configuration only |
| `site_url` | Site URLs | All configured URLs |
| `custom_dimensions` | Custom dimensions | If plugin active. Imported when the table exists; an occupied slot (scope + index) is left unchanged |
| `log_page_view_time` | Time on page per pageview | Matomo 6 only. Skipped when the target has no such table. Matomo 5 imports keep using `time_spent_ref_action` |
| `log_visit.consent` | Consent flag | Exported when the column exists (Matomo 6). Dropped on import into a database without that column |

### ID Remapping

During import, IDs are remapped to the target database:
- `idsite` → New site ID, or the selected existing site
- `idvisit` → New visit IDs
- `idlink_va` → New visit-action IDs (also used by conversions and Matomo 6 page-view time)
- `idaction` → New or existing action IDs (deduplicated), including entry/exit pages, events and ecommerce SKUs
- `idgoal` → Kept when that goal id is free on the target site, otherwise the next free id. Ecommerce orders (`0`) and abandoned carts (`-1`) stay unchanged
- Binary values (`idvisitor`, `config_id`, `location_ip`) are stored byte for byte

Backups created with 1.1.0 or newer use format 2 and should be imported with 1.1.0 or newer. Gzip (`.jsonl.gz`) is only a compressed wrapper around that same JSONL file; 1.2.0 reads both. Older backup files still import. Visitor IDs in files exported by 1.0.x may already be damaged; export those sites again with 1.2.0.

### Performance Considerations

**Chunked Processing:**
- Visits are processed in batches of 100
- Actions are exported in chunks of 1,000
- Memory is freed after each chunk

**Timeout Protection:**
- Automatic PHP execution time extension
- Memory limit adjustment to 512MB minimum
- Progress tracking every 100 visits

## 🐛 Troubleshooting

### Export Issues

**Problem:** Export times out or fails
- **Solution:** Increase PHP `max_execution_time` in php.ini
- **Solution:** Increase `memory_limit` to 512M or higher
- **Solution:** Export during low-traffic hours

**Problem:** Download file is corrupt or incomplete
- **Solution:** Check server error logs for PHP errors
- **Solution:** Ensure sufficient disk space on server
- **Solution:** Export a shorter date range, or use `siteportablebackup:export` from the console

### Import Issues

**Problem:** "Visit-ID nicht gefunden im Mapping" error
- **Solution:** Backup file is corrupted or incomplete
- **Solution:** Re-export the data with current plugin version
- **Solution:** Check that all visit entries are present before action entries

**Problem:** Import succeeds but no data appears
- **Solution:** Regenerate archives using command line or admin interface
- **Solution:** Wait for scheduled archive processing cron job
- **Solution:** Clear browser cache and reload Matomo

**Problem:** Memory limit exceeded during import
- **Solution:** Increase PHP `memory_limit` to 1G or higher
- **Solution:** Split large backup files manually (advanced)

### General Issues

**Problem:** Plugin doesn't appear in admin menu
- **Solution:** Ensure plugin is activated
- **Solution:** Check that you have admin or superuser access
- **Solution:** Clear Matomo cache

## 🔒 Security Considerations

- Backup files contain sensitive visitor data
- Store backup files in secure locations
- Use encrypted connections for file transfers
- Follow your organization's data protection policies
- Consider GDPR/privacy regulations when exporting data
- Only share backup files with authorized personnel

## 🤝 Contributing

Contributions are welcome! Please feel free to submit a Pull Request.

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

## 📄 License

This plugin is licensed under the GNU General Public License v3.0 or later.
See [LICENSE](https://www.gnu.org/licenses/gpl-3.0.html) for more information.

## 🙏 Credits

Developed by **Simon Pokorny**
- Email: matomo@dlx-media.com
- GitHub: [@withvision](https://github.com/withvision)

## 📞 Support

- **Issues:** [GitHub Issues](https://github.com/withvision/SitePortableBackup/issues)
- **Forum:** [Matomo Forum](https://forum.matomo.org)
- **Documentation:** [GitHub Wiki](https://github.com/withvision/SitePortableBackup/wiki)

## ⚖️ Disclaimer

**USE AT YOUR OWN RISK**

This plugin has been tested on multiple test systems and works reliably. However:
- Always create database backups before importing data
- Test on a staging environment first
- Verify data integrity after migration
- The author is not responsible for data loss or corruption

## 🗺️ Roadmap

Potential future features:
- [x] Date range filtering for exports
- [ ] Partial imports (specific date ranges)
- [ ] Export/import of segments
- [x] CLI commands for automated backups
- [x] Compression support for backup files
- [ ] Backup encryption
- [ ] Multi-site batch export

## 📊 Statistics

- **Version:** 1.2.0
- **Status:** Production ready
- **Schema checked against:** Matomo 4.x, 5.x and 6.x
- **Language:** PHP, Twig, JavaScript

---

**⭐ If this plugin helps you, please consider starring the repository!**
