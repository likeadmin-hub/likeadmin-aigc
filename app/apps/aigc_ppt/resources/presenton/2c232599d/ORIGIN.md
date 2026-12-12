# Presenton default presentation templates

Source: https://github.com/presenton/presenton/tree/2c232599d018644856303585061f749eedb3685d/templates

The sixteen template definitions and 383 source layouts are retained verbatim. The package also includes the templates' source images, SVG elements, licensed fonts and previews. The accompanying `LICENSE` and `NOTICE` are the repository's Apache 2.0 license and notice. The font files retain their original font metadata. Font licenses provided in the repository are under `font-licenses/`. Arimo and Tinos specify Apache 2.0 in their embedded license metadata.

Preview and presentation generation resolve asset locations through the local, versioned catalog. The two shared placeholder files come from the same upstream commit under `servers/fastapi/static/`. The shared DMSans, Montserrat, PlayfairDisplay and Poppins files are sourced from `servers/nextjs/public/vendor/fonts/` in that commit. Albert Sans and its OFL license come from [Google Fonts](https://github.com/google/fonts/tree/97b86ff6f36da243cc5de16185f9e82eebec2970/ofl/albertsans).

The Civic layout keeps its original Proxima Nova Bold font name in the source definition. The binary is excluded and the catalog resolves that font to Civic's bundled Arimo Bold. The nine source icon URLs on Presenton's S3 host use the shared placeholder icon so generated presentations have no dependency on those cloud files.
