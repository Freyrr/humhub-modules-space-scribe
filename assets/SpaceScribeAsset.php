<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\assets;

use humhub\components\assets\AssetBundle;

/**
 * Script and styles of the pages that export.
 */
class SpaceScribeAsset extends AssetBundle
{
    public $sourcePath = '@space-scribe/resources';

    // Not the fonts of the PDF files, which no page needs.
    public $publishOptions = ['only' => ['js/*', 'css/*']];

    public $js = ['js/humhub.spaceScribe.js'];

    public $css = ['css/space-scribe.css'];
}
