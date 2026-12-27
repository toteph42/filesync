<?php
declare(strict_types=1);

/*
 * 	This File is part of Toteph42 FilesyncBundle
 *
 *	@copyright	(c) Florian Daeumling, Germany. All right reserved
 * 	@license 	https://www.gnu.org/licenses/gpl-3.0.en.html
 */

namespace Toteph42\FilesyncBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

class FilesyncBundle extends Bundle
{
    // bundle root is one level above src/, so Contao finds the contao/ folder
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
