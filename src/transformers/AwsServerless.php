<?php
/**
 * AWS Serverless Image Handler transformer for Imager X
 *
 * @link      https://www.spacecat.ninja
 * @copyright Copyright (c) 2022 André Elvan
 */

namespace spacecatninja\awsserverlesstransformer\transformers;

use Craft;
use craft\base\Component;
use craft\awss3\Fs;
use craft\elements\Asset;

use craft\helpers\App;
use spacecatninja\awsserverlesstransformer\AwsServerlessTransformer;
use spacecatninja\awsserverlesstransformer\helpers\AwsServerlessHelpers;
use spacecatninja\awsserverlesstransformer\models\AwsServerlessTransformedImageModel;
use spacecatninja\awsserverlesstransformer\models\Settings;
use spacecatninja\imagerx\services\ImagerService;
use spacecatninja\imagerx\transformers\TransformerInterface;
use spacecatninja\imagerx\exceptions\ImagerException;

class AwsServerless extends Component implements TransformerInterface
{

    public static array $strategyKeyTranslate = [
        'fit' => 'inside',
        'crop' => 'cover',
        'stretch' => 'fill',
        'letterbox' => 'contain'
    ];

    public static array $formatTranslate = [
        'jpg' => 'jpeg',
        'JPG' => 'jpeg',
        'JPEG' => 'jpeg',
        'PNG' => 'png'
    ];

    /**
     * Output formats the image handler can create. Other formats fall back to JPEG, or PNG for SVG.
     */
    public static array $supportedOutputFormats = ['jpeg', 'png', 'webp', 'gif', 'avif', 'tiff', 'tif', 'heif'];

    /**
     * @param Asset|string $image
     * @param array $transforms
     *
     * @return array|null
     *
     * @throws ImagerException
     */
    public function transform(Asset|string $image, array $transforms): ?array
    {
        if (!$image instanceof Asset) {
            $message = 'The AWS Serverless Image Handler transformer can only transform assets in AWS S3 volumes, not external URLs or local paths.';
            Craft::error($message, __METHOD__);
            throw new ImagerException($message);
        }

        $transformedImages = [];

        foreach ($transforms as $transform) {
            $transformedImages[] = $this->getTransformedImage($image, $transform);
        }

        return $transformedImages;
    }

    /**
     * @param Asset $image
     * @param array $transform
     *
     * @return AwsServerlessTransformedImageModel
     * @throws ImagerException
     */
    private function getTransformedImage(Asset $image, array $transform): AwsServerlessTransformedImageModel
    {
        /** @var Settings $settings */
        $settings = AwsServerlessTransformer::getInstance()?->getSettings();
        $config = ImagerService::getConfig();
        $transformerParams = $transform['transformerParams'] ?? [];
        $bgColor = $config->getSetting('bgColor', $transform);
        
        $requestParams = [
            'bucket' => App::parseEnv($settings->defaultBucket)
        ];

        // Get bucket from volume if possible
        try {
            $fs = $image->getVolume()->getFs();

            if ($fs instanceof Fs) {
                $bucket = App::parseEnv($fs->bucket);
                $requestParams['bucket'] = $bucket;
            }
        } catch (\Throwable $e) {
            Craft::error('Could not get filesystem from image: ' . $e->getMessage(), __METHOD__);
        }

        $requestParams['key'] = AwsServerlessHelpers::getImageKey($image);

        $edits = [
            'resize' => $transformerParams['resize'] ?? []
        ];
        
        unset($transformerParams['resize']);

        // Should we keep meta data?
        if (!$config->getSetting('removeMetadata', $transform) || $config->getSetting('preserveColorProfiles', $transform)) {
            $edits['withMetadata'] = true;
        }

        // Newer versions of the image handler keep metadata by default, and only strips it with these.
        if ($config->getSetting('removeMetadata', $transform)) {
            $edits['stripExif'] = true;

            if (!$config->getSetting('preserveColorProfiles', $transform)) {
                $edits['stripIcc'] = true;
            }
        }

        // Set resize 
        if (isset($transform['width'])) {
            if (isset($transform['pad'])) {
                $edits['resize']['width'] = $transform['width'] - $transform['pad'][1] - $transform['pad'][3];
            } else {
                $edits['resize']['width'] = $transform['width'];
            }
        }
        
        if (isset($transform['height'])) {
            if (isset($transform['pad'])) {
                $edits['resize']['height'] = $transform['height'] - $transform['pad'][0] - $transform['pad'][2];
            } else {
                $edits['resize']['height'] = $transform['height'];
            }
        }
        
        // Handle position
        if (isset($transform['position']) && !isset($edits['resize']['position'])) {
            $edits['resize']['position'] = AwsServerlessHelpers::getPosition($transform['position']);
        }
        
        // Convert mode to fit
        if (!isset($edits['resize']['fit'])) {
            $edits['resize']['fit'] = self::$strategyKeyTranslate[$transform['mode'] ?? 'crop'] ?? 'cover';
        }

        // If mode is letterbox, add letterbox color definition
        if ($edits['resize']['fit'] === 'contain' && !isset($edits['resize']['background'])) {
            $letterboxDef = $config->getSetting('letterbox', $transform);
            $edits['resize']['background'] = AwsServerlessHelpers::getLetterboxColor($letterboxDef);
        }
       
        // If padding is set, add it.
        if (isset($transform['pad']) && !isset($edits['extend'])) {
            $edits['extend'] = [
                'top' => $transform['pad'][0],
                'bottom' => $transform['pad'][2],
                'left' => $transform['pad'][3],
                'right' => $transform['pad'][1]
            ];
            
            if (!empty($bgColor) && $bgColor !== 'transparent') {
                $edits['extend']['background'] = AwsServerlessHelpers::parseColor($bgColor);
            }
        }
        
        // Set format
        $format = strtolower((string)($transformerParams['toFormat'] ?? $transform['format'] ?? $image->getExtension()));

        if ($format === 'gif') { // If format is `gif`, we have to deal with it...
            if (!empty($settings->autoConvertGif)) {
                if (is_string($settings->autoConvertGif)) {
                    $format = $settings->autoConvertGif;
                } else {
                    $format = 'png';
                }
            } else {
                $message = 'The AWS Serverless Image Handler does not support converting images to GIF. Please use `autoConvertGif` or add conditionals to avoid passing in GIFs.';
                Craft::error($message, __METHOD__);
                throw new ImagerException($message);
            }
        }

        $format = self::$formatTranslate[$format] ?? $format;

        // The image handler can't create every format, ie HEIC, BMP, JXL and SVG.
        if (!\in_array($format, self::$supportedOutputFormats, true)) {
            $fallbackFormat = $format === 'svg' ? 'png' : 'jpeg';
            Craft::warning('The AWS Serverless Image Handler can not create `' . $format . '` images, `' . $fallbackFormat . '` was used instead.', __METHOD__);
            $format = $fallbackFormat;
        }

        $edits['toFormat'] = $format;
        $edits[$format] = $transformerParams[$format] ?? AwsServerlessHelpers::getFormatOptions($format, $config, $transform);
        
        unset($transformerParams['toFormat'], $transformerParams['jpeg'], $transformerParams['png'], $transformerParams['webp']);

        // Add bg color
        if (!empty($bgColor) && $bgColor !== 'transparent') {
            if (!isset($edits['flatten'])) {
                $edits['flatten'] = [];
            }
            $edits['flatten']['background'] = AwsServerlessHelpers::parseColor($bgColor);
        }

        // Effects
        if (isset($transform['effects'])) {
            $effects = $transform['effects'];
            $edits = array_merge($edits, AwsServerlessHelpers::convertEffects($effects));
        }
        
        // Merge the rest of the submitted `transformParams` into edits
        $edits = array_merge($edits, $transformerParams);

        $requestParams['edits'] = $edits;

        // The image handler ignores keys it doesn't know, but they change the URL
        if ($settings->cacheBust && $image->dateModified !== null) {
            $requestParams['modified'] = $image->dateModified->getTimestamp();
        }

        // Encode the $config and create the $url
        try {
            $encodedRequestParams = json_encode($requestParams, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK);
        } catch (\Throwable $e) {
            Craft::error($e->getMessage());
            throw new ImagerException($e->getMessage());
        }

        $path = '/' . base64_encode($encodedRequestParams);
        $url = rtrim((string)App::parseEnv($settings->distributionUrl), '/') . $path;
        $signatureKey = (string)App::parseEnv($settings->signatureKey);

        if (!empty($signatureKey)) {
            // Prepare the signature if the settings model has a key we should use
            $signature = hash_hmac('sha256', $path, $signatureKey);
            // Append the signature to the URL
            $url .= '?signature=' . $signature;
        }
        
        return new AwsServerlessTransformedImageModel($url, $image, $requestParams);
    }
}
