<?php

namespace App\Exceptions\Service\Image;

use RuntimeException;

class ImageDownloadFailedException extends RuntimeException
{
    public function __construct(?string $reason)
    {
        parent::__construct($reason === null
            ? 'The node finished downloading the image, but the image is not on its storage.'
            : "The node couldn't download the image: {$reason}");
    }
}
