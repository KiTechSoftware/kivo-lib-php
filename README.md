# Kivo for PHP

A native PHP implementation of Kivo 1.0. Read and resolve documents, emit canonical Kivo, format source, and validate native and JSON schemas. No Rust backend or third-party runtime dependencies are required.

## Requirements

PHP 8.2 or later with JSON and PCRE.

## Usage

~~~php
require 'autoload.php';

use KiTechSoftware\Kivo\Kivo;

$document = Kivo::read("host = \"localhost\"\nport = 8080\n");
$canonical = Kivo::canonical($document);
$formatted = Kivo::format("port=8080\n");
~~~

Composer also loads the library through its generated autoloader. Install from the VCS repository until the package is published to Packagist.

Kivo::execute accepts a JSON request for reading, canonicalization, formatting, schema checking, and validation. It returns an array with native values or structured diagnostics. Resource access requires explicit authority and supplied resources.


## Development

Run `php tests/run.php` for unit tests.

## License

Apache License 2.0. Unicode identifier range data is covered by the included Unicode license.
