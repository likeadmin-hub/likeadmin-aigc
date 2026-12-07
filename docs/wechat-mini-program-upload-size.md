# WeChat Mini Program upload size

The Mini Program production build limits the main source package to 1750 KiB and each source subpackage to 2048 KiB. WeChat CI adds compiler output, so the release also needs a compiled-size check. Keep the root `.artifact.meta.json` in formal artifacts for integrity validation.

Both manual and platform draft uploads omit the inventory from the temporary project and exclude it again through `ci.Project.ignores`. The shared artifact keeps its signed inventory. Authentication must succeed before the uploader starts compilation.

Before release, run `npm run check:mp-weixin-upload-size` from `web/uniapp` with the same `miniprogram-ci` installation used for uploads. Set `MINIPROGRAM_CI_MODULE` to its absolute module directory if it is installed outside the frontend project. The checker runs `getCompiledResult` with the upload compiler settings and enforces the 2 MiB limit per compiled package. It uses a local fixture for project attributes and makes no upload request.

SDK 2.1.31 reproduces the 1.0.432 failure: compiled main 2,334,096 bytes, including the 195,144-byte internal inventory. The raw-only main measurement of 1,968,701 bytes omitted that inventory and CI transformations.

Shared workbench components retain their original shared paths. Unreferenced legacy login icons and background images were removed after checking source and install defaults. Business entry points and current icons remain available.

For 1.0.434, preserve JS/WXML minification but set minifyWXSS=false: UniApp emits minimized WXSS already and CI 2.1.31 expands these styles when minimizing them again. Verify compiled size with these exact upload settings.
