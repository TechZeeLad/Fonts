# Changelog

## 2.1.0
- Drop-in fonts: copy a font folder or .zip into `data/import/` and it is imported automatically (metadata from the font files, optional `meta.json` and license file). New: `src/Importer.php`, `bin/import.php`; the container entrypoint watches the folder.

## 1.0.0
- First release: Google-compatible CSS API, catalog site, font pages with embed builder, documentation with Markdown export, PHP/Node/Nginx caching helpers, admin portal, Alata as the first font.
