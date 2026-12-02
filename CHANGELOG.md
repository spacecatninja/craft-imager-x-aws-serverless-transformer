# AWS Serverless Image Handler transformer for Imager X Changelog

## 3.0.3 - Unreleased

> [!NOTE]
> This is the last release of this plugin. AWS has renamed the Serverless Image Handler to Dynamic Image Transformation for Amazon CloudFront, and its successor is the [AWS DIT transformer for Imager X](https://github.com/spacecatninja/craft-imager-x-aws-dit-transformer).
>
> Transform URLs change for transforms with `removeMetadata` enabled, and for transforms that set `quality`, `jpegQuality`, `webpQuality`, `pngCompressionLevel` or `interlace`. The image handler processes those images again the first time they're requested.

### Added
- Added the `cacheBust` config setting. When enabled, the asset's modification date is added to transform URLs, so that they change when the file changes (thanks, @justinmacleod).

### Fixed
- Fixed an issue where the left and right values of the `pad` transform parameter were swapped.
- Fixed `quality`, `jpegQuality`, `webpQuality`, `pngCompressionLevel` and `interlace` being ignored when they were set on a transform, instead of in the config.
- Fixed `removeMetadata` having no effect with version 8.0.3 or later of the image handler, which keeps metadata by default. The transformer now also sends `stripExif`, and `stripIcc` unless `preserveColorProfiles` is enabled. Versions 7.0.5 to 8.0.2 keep the metadata either way.
- Fixed transforms failing for images with uppercase or mixed case file extensions, like `GIF`, `WEBP` and `AVIF`.
- Fixed transforms failing for SVG images when no `format` was set. They're now converted to PNG.
- Fixed a type error when transforming an external URL or a local path. The exception now explains that only assets in AWS S3 volumes can be transformed.
- Fixed environment variables not being resolved in the `distributionUrl` and `signatureKey` config settings.
- Fixed deprecation warnings about implicitly nullable parameters on PHP 8.4.

## 3.0.2 - 2024-04-29

### Fixed
- Fixed an issue with double slashes (thanks, @samuelbirch).

## 3.0.1 - 2024-04-26

### Fixed
- Fixed an issue with uppercase file extensions (thanks, @chadwells).

## 3.0.0 - 2024-02-11

### Added
- Added support for Craft 5

## 2.1.0 - 2023-06-21

### Added
- Added `signatureKey` config setting and support for creating signed URLs (Thanks, @mattstein).

## 2.0.0 - 2022-05-04

### Added
- Added support for Craft 4


## 1.0.0 - 2020-10-11

### Added
- Initial release
