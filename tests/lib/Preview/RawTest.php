<?php
/**
 * @author Mikhail Teterin <github-2026@virtual-estates.net>
 *
 * @copyright Copyright (c) 2026, ownCloud GmbH
 * @license AGPL-3.0
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace Test\Preview;

use Icewind\Streams\CallbackWrapper;
use OC\Preview\Raw;
use OCP\Files\File;
use OCP\Files\Storage\IStorage;
use Test\TestCase;

/**
 * The files used here have no sensor data, so a preview can only come from an
 * embedded JPEG: without a suitable one getThumbnail() must return false.
 *
 * @requires extension imagick
 */
class RawTest extends TestCase {
	private const RED = [255, 0, 0];
	private const GREEN = [0, 255, 0];
	private const BLUE = [0, 0, 255];
	private const WHITE = [255, 255, 255];

	/**
	 * @param int[] $topLeft color of the top left quadrant, the rest is $other
	 */
	private function makeJpeg(int $width, int $height, array $topLeft, array $other): string {
		$image = \imagecreatetruecolor($width, $height);
		\imagefill($image, 0, 0, \imagecolorallocate($image, ...$other));
		\imagefilledrectangle(
			$image,
			0,
			0,
			\intdiv($width, 2),
			\intdiv($height, 2),
			\imagecolorallocate($image, ...$topLeft)
		);
		\ob_start();
		\imagejpeg($image, null, 95);
		return \ob_get_clean();
	}

	/**
	 * Builds a TIFF file with the JPEGs in sub-IFDs - the way Nikon does it.
	 *
	 * @param string[] $jpegs
	 * @param bool $asStrips use StripOffsets instead of JPEGInterchangeFormat
	 */
	private function makeRaw(array $jpegs, int $orientation = 1, bool $bigEndian = false, bool $asStrips = false): string {
		$s = $bigEndian ? 'n' : 'v';
		$l = $bigEndian ? 'N' : 'V';
		$long = function (int $tag, int $value, int $count = 1) use ($s, $l): string {
			return \pack("$s$s$l$l", $tag, 4, $count, $value);
		};
		# a SHORT is left-justified in the 4-byte value field
		$short = function (int $tag, int $value) use ($s, $l): string {
			return \pack("$s$s$l$s$s", $tag, 3, 1, $value, 0);
		};

		$subIfdLength = 2 + 3 * 12 + 4;
		$listAt = 8 + 2 + 2 * 12 + 4;
		$subIfdsAt = $listAt + 4 * \count($jpegs);
		$dataAt = $subIfdsAt + $subIfdLength * \count($jpegs);

		$offsets = $subIfds = $data = '';
		foreach (\array_values($jpegs) as $i => $jpeg) {
			$offsets .= \pack($l, $subIfdsAt + $i * $subIfdLength);
			$subIfds .= \pack($s, 3) . $short(0x103, 6)
				. $long($asStrips ? 0x111 : 0x201, $dataAt + \strlen($data))
				. $long($asStrips ? 0x117 : 0x202, \strlen($jpeg))
				. \pack($l, 0);
			$data .= $jpeg;
		}
		# The value field holds a lone sub-IFD's offset, but the offset of a list of several
		$subIfdsValue = \count($jpegs) === 1 ? $subIfdsAt : $listAt;

		return ($bigEndian ? 'MM' : 'II') . \pack("$s$l", 42, 8)
			. \pack($s, 2)
			. $short(0x112, $orientation)
			. $long(0x14A, $subIfdsValue, \count($jpegs))
			# "next IFD" refers back to the first one: this must not loop
			. \pack($l, 8)
			. $offsets . $subIfds . $data;
	}

	private function makeFile(string $content, ?callable $wrap = null): File {
		$file = $this->createMock(File::class);
		# Falling back to the sensor data opens the file for the second time
		$file->method('fopen')->willReturnCallback(function () use ($content, $wrap) {
			$stream = \fopen('php://memory', 'rb+');
			\fwrite($stream, $content);
			\rewind($stream);
			return $wrap === null ? $stream : $wrap($stream);
		});
		$file->method('getMimeType')->willReturn('image/x-dcraw');
		$file->method('getSize')->willReturn(\strlen($content));
		$file->method('getPath')->willReturn('/test/picture.nef');
		return $file;
	}

	private function assertColorAt(array $rgb, \OC_Image $image, float $x, float $y): void {
		$pixel = \imagecolorsforindex($image->resource(), \imagecolorat(
			$image->resource(),
			(int)($x * $image->width()),
			(int)($y * $image->height())
		));
		foreach (['red', 'green', 'blue'] as $i => $channel) {
			$this->assertEqualsWithDelta($rgb[$i], $pixel[$channel], 30, "$channel at $x, $y");
		}
	}

	public function providesSizes(): array {
		return [
			# requested size, resulting size, color of the JPEG to be used
			'thumbnail' => [32, 32, 32, 24, self::RED],
			'exactly the small one' => [160, 120, 160, 120, self::RED],
			'slightly more than the small one' => [200, 200, 200, 150, self::GREEN],
			'limited by the height only' => [2000, 600, 800, 600, self::GREEN],
			'more than the medium one' => [1500, 1500, 1500, 1125, self::BLUE],
			'slightly more than the large one' => [2000, 2000, 1600, 1200, self::BLUE],
		];
	}

	/**
	 * @dataProvider providesSizes
	 */
	public function testUsesTheBestSuitedJpeg(int $maxX, int $maxY, int $width, int $height, array $color): void {
		$content = $this->makeRaw([
			$this->makeJpeg(1600, 1200, self::BLUE, self::BLUE),
			$this->makeJpeg(160, 120, self::RED, self::RED),
			$this->makeJpeg(800, 600, self::GREEN, self::GREEN),
		]);

		$image = (new Raw())->getThumbnail($this->makeFile($content), $maxX, $maxY, false);

		$this->assertNotFalse($image);
		$this->assertSame([$width, $height], [$image->width(), $image->height()]);
		$this->assertColorAt($color, $image, 0.5, 0.5);
	}

	public function testDoesNotUseATooSmallJpeg(): void {
		$content = $this->makeRaw([$this->makeJpeg(160, 120, self::RED, self::RED)]);

		$this->assertFalse((new Raw())->getThumbnail($this->makeFile($content), 220, 220, false));
	}

	public function providesFileSizes(): array {
		return [
			# is the storage local, sizes of the JPEG and of the rest in KB, is there a preview
			'small file' => [false, 10, 10, true],
			'large local file' => [true, 10, 2000, true],
			'large remote file' => [false, 10, 2000, false],
			'large JPEG' => [true, 2000, 10, false],
		];
	}

	/**
	 * @dataProvider providesFileSizes
	 */
	public function testRespectsTheFileSizeLimit(bool $isLocal, int $jpegSize, int $restSize, bool $expected): void {
		$jpeg = $this->makeJpeg(160, 120, self::RED, self::RED) . \str_repeat("\0", $jpegSize * 1024);
		$file = $this->makeFile($this->makeRaw([$jpeg]) . \str_repeat("\0", $restSize * 1024));
		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn($isLocal);
		$file->method('getStorage')->willReturn($storage);
		$config = \OC::$server->getConfig();
		$config->setSystemValue('preview_max_filesize_image', 1);
		try {
			$image = (new Raw())->getThumbnail($file, 32, 32, false);
			$this->assertSame($expected, $image !== false);
		} finally {
			$config->deleteSystemValue('preview_max_filesize_image');
		}
	}

	public function providesLayouts(): array {
		return [
			'little-endian' => [false, false],
			'big-endian' => [true, false],
			'little-endian, strips' => [false, true],
			'big-endian, strips' => [true, true],
		];
	}

	/**
	 * @dataProvider providesLayouts
	 */
	public function testReadsAllLayouts(bool $bigEndian, bool $asStrips): void {
		foreach ([1, 2] as $count) {
			$jpegs = \array_fill(0, $count, $this->makeJpeg(160, 120, self::RED, self::RED));
			$content = $this->makeRaw($jpegs, 1, $bigEndian, $asStrips);

			$this->assertNotFalse((new Raw())->getThumbnail($this->makeFile($content), 32, 32, false));
		}
	}

	private function makeBox(string $type, string $content): string {
		return \pack('N', 4 + \strlen($type) + \strlen($content)) . $type . $content;
	}

	public function providesOtherFormats(): array {
		$jpeg = $this->makeJpeg(400, 300, self::RED, self::WHITE);
		# only has the orientation
		$tiff = "II*\0" . \pack('V', 8) . \pack('vvvVvvV', 1, 0x112, 3, 1, 6, 0, 0);

		# The second value stands for either of the forms: the common length of all
		# samples, or 0, followed by the length of each
		$cr3 = function (string $lengths) use ($jpeg, $tiff): string {
			$make = function (int $offset) use ($lengths, $tiff): string {
				return $this->makeBox('ftyp', "crx \0\0\0\1crx isom")
					. $this->makeBox(
						'moov',
						$this->makeBox(
							"uuid\x85\xC0\xB6\x87\x82\x0F\x11\xE0\x81\x11\xF4\xCE\x46\x2B\x6A\x48",
							$this->makeBox('CNCV', 'CanonCR3_001') . $this->makeBox('CMT1', $tiff)
						)
						. $this->makeBox('trak', $this->makeBox('tkhd', '') . $this->makeBox(
							'mdia',
							$this->makeBox('minf', $this->makeBox(
								'stbl',
								$this->makeBox('stsz', "\0\0\0\0" . $lengths)
								. $this->makeBox('co64', \pack('NNJ', 0, 1, $offset))
							))
						))
					)
					. $this->makeBox('mdat', '');
			};
			return $make(\strlen($make(0))) . $jpeg;
		};

		$rw2 = "IIU\0" . \pack('V', 8) . \pack('v', 2)
			. \pack('vvVV', 0x2E, 7, \strlen($jpeg), 8 + 2 + 24 + 4)
			. \pack('vvVvv', 0x112, 3, 1, 6, 0) . \pack('V', 0) . $jpeg;

		$jpegWithExif = \substr($jpeg, 0, 2) . "\xFF\xE1" . \pack('n', 8 + \strlen($tiff)) . "Exif\0\0" . $tiff
			. \substr($jpeg, 2);
		$raf = \str_pad('FUJIFILMCCD-RAW 0201', 84, "\0") . \pack('NN', 100, \strlen($jpegWithExif))
			. \str_repeat("\0", 8) . $jpegWithExif;

		return [
			'CR3' => [$cr3(\pack('NN', \strlen($jpeg), 1))],
			'CR3, list of lengths' => [$cr3(\pack('NNN', 0, 1, \strlen($jpeg)))],
			'RAF' => [$raf],
			'RW2' => [$rw2],
		];
	}

	/**
	 * All of the files are for a picture taken with the camera turned
	 *
	 * @dataProvider providesOtherFormats
	 */
	public function testReadsOtherFormats(string $content): void {
		$image = (new Raw())->getThumbnail($this->makeFile($content), 100, 100, false);

		$this->assertNotFalse($image);
		$this->assertSame([75, 100], [$image->width(), $image->height()]);
		$this->assertColorAt(self::RED, $image, 0.75, 0.25);
		$this->assertColorAt(self::WHITE, $image, 0.25, 0.25);
	}

	/**
	 * Without a JPEG the sensor data has to be used. The file is a DNG with a
	 * 128x96 picture, the top left quadrant of which is lit.
	 */
	public function testDevelopsTheSensorData(): void {
		$width = 128;
		$height = 96;
		$pixels = '';
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				$pixels .= \pack('v', $x < $width / 2 && $y < $height / 2 ? 60000 : 0);
			}
		}
		# tag, type, count, value
		$tags = [
			[0xFE, 4, 1, 0],
			[0x100, 4, 1, $width],
			[0x101, 4, 1, $height],
			[0x102, 3, 1, 16],
			[0x103, 3, 1, 1],
			[0x106, 3, 1, 32803],
			[0x10F, 2, 4, 0x43424100],
			[0x110, 2, 4, 0x43424100],
			[0x111, 4, 1, 8 + 2 + 17 * 12 + 4],
			[0x112, 3, 1, 6],
			[0x115, 3, 1, 1],
			[0x116, 4, 1, $height],
			[0x117, 4, 1, \strlen($pixels)],
			[0x828D, 3, 2, 0x20002],
			[0x828E, 1, 4, 0x02010100],
			[0xC612, 1, 4, 0x401],
			[0xC61D, 4, 1, 65535],
		];
		$content = "II*\0" . \pack('Vv', 8, \count($tags));
		foreach ($tags as $tag) {
			$content .= \pack('vvVV', ...$tag);
		}
		$content .= \pack('V', 0) . $pixels;
		if (\count(\Imagick::queryFormats('DNG')) === 0) {
			$this->markTestSkipped('This ImageMagick build does not support raw files');
		}

		$image = (new Raw())->getThumbnail($this->makeFile($content), 64, 64, false);

		$this->assertNotFalse($image);
		$this->assertSame([48, 64], [$image->width(), $image->height()]);
		$brightness = function (float $x, float $y) use ($image): int {
			$color = \imagecolorat($image->resource(), (int)($x * $image->width()), (int)($y * $image->height()));
			return \array_sum(\imagecolorsforindex($image->resource(), $color));
		};
		$this->assertGreaterThan(300 + $brightness(0.25, 0.25), $brightness(0.75, 0.25));
		$this->assertGreaterThan(300 + $brightness(0.75, 0.75), $brightness(0.75, 0.25));
	}

	public function testExtensionsAreRecognized(): void {
		$detector = \OC::$server->getMimeTypeDetector();
		foreach (['arw', 'cr2', 'cr3', 'crw', 'dng', 'mos', 'mrw', 'nef', 'nrw', 'orf', 'pef', 'raf', 'rw2', 'rwl', 'srw'] as $extension) {
			$this->assertSame('image/x-dcraw', $detector->detectPath("picture.$extension"));
		}
	}

	public function providesOrientations(): array {
		return [
			# where the top left corner of the stored picture belongs
			[1, 0.25, 0.25],
			[2, 0.75, 0.25],
			[3, 0.75, 0.75],
			[4, 0.25, 0.75],
			[5, 0.25, 0.25],
			[6, 0.75, 0.25],
			[7, 0.75, 0.75],
			[8, 0.25, 0.75],
		];
	}

	/**
	 * @dataProvider providesOrientations
	 */
	public function testAppliesTheOrientation(int $orientation, float $x, float $y): void {
		$content = $this->makeRaw([$this->makeJpeg(400, 300, self::RED, self::WHITE)], $orientation);

		$image = (new Raw())->getThumbnail($this->makeFile($content), 100, 100, false);

		$this->assertNotFalse($image);
		$this->assertSame(
			$orientation < 5 ? [100, 75] : [75, 100],
			[$image->width(), $image->height()]
		);
		foreach ([0.25, 0.75] as $atX) {
			foreach ([0.25, 0.75] as $atY) {
				$expected = $atX === $x && $atY === $y ? self::RED : self::WHITE;
				$this->assertColorAt($expected, $image, $atX, $atY);
			}
		}
	}

	/**
	 * Wrapped streams, such as File::fopen() returns, give fread() 8KB at most
	 */
	public function testReadsWrappedStreams(): void {
		$jpeg = $this->makeJpeg(160, 120, self::RED, self::RED);
		# the size of the picture is more than 8KB into the JPEG
		$jpeg = \substr($jpeg, 0, 2) . "\xFF\xE1" . \pack('n', 60002) . \str_repeat("\0", 60000) . \substr($jpeg, 2);
		$file = $this->makeFile($this->makeRaw([$jpeg]), function ($stream) {
			return CallbackWrapper::wrap($stream);
		});

		$this->assertNotFalse((new Raw())->getThumbnail($file, 32, 32, false));
	}

	/**
	 * Lossless JPEG is what the sensor data may be compressed with
	 */
	public function testIgnoresLosslessJpeg(): void {
		$jpeg = $this->makeJpeg(160, 120, self::RED, self::RED);
		$lossless = \str_replace("\xFF\xC0\x00\x11", "\xFF\xC3\x00\x11", $jpeg, $replaced);
		$this->assertSame(1, $replaced);
		$content = $this->makeRaw([$lossless, $this->makeJpeg(800, 600, self::GREEN, self::GREEN)]);

		$image = (new Raw())->getThumbnail($this->makeFile($content), 32, 32, false);

		$this->assertNotFalse($image);
		$this->assertColorAt(self::GREEN, $image, 0.5, 0.5);
	}

	/**
	 * No prefix of a file may cause anything worse than a missing preview
	 */
	public function testSurvivesTruncatedFiles(): void {
		$files = [$this->makeRaw([
			$this->makeJpeg(160, 120, self::RED, self::RED),
			$this->makeJpeg(80, 60, self::RED, self::RED),
		])];
		foreach ($this->providesOtherFormats() as [$content]) {
			$files[] = $content;
		}
		foreach ($files as $content) {
			$headers = \strpos($content, "\xFF\xD8");
			for ($length = 0; $length < \strlen($content); $length += $length < $headers ? 7 : 499) {
				$file = $this->makeFile(\substr($content, 0, $length));
				# There may be enough data for a smaller JPEG
				$image = (new Raw())->getThumbnail($file, 32, 32, false);
				$this->assertTrue($image === false || $image->valid(), "$length bytes");
			}
		}
	}

	public function providesMaliciousFiles(): array {
		# as many as are not ignored outright
		$count = 1000;
		$list = 8 + 2 + 12 * $count + 4;
		$repeatedTag = "II*\0" . \pack('V', 8) . \pack('v', $count)
			. \str_repeat(\pack('vvVV', 0x14A, 4, 20, $list), $count) . \pack('V', 8)
			. \str_repeat(\pack('V', 0), 20);

		# IFDs of 18 bytes, each of which refers to all of them
		$offsets = \range(8, 8 + 18 * 89, 18);
		$list = 8 + 18 * 90;
		$allToAll = "II*\0" . \pack('V', 8)
			. \str_repeat(\pack('vvvVVV', 1, 0x14A, 4, 90, $list, 0), 90)
			. \pack('V*', ...$offsets);

		# The IFDs overlap, each has the maximum number of entries
		$hugeIfds = "II*\0" . \pack('V', 8) . \pack('vvvVVV', 1, 0x14A, 4, 99, 26, 0)
			. \pack('V*', ...\range(422, 422 + 98)) . \str_repeat("\xFF", 12 * 65536);

		return [
			'repeated tag' => [$repeatedTag],
			'huge IFDs' => [$hugeIfds],
			'all IFDs refer to all' => [$allToAll],
		];
	}

	/**
	 * A small file can refer to millions of IFDs
	 *
	 * @dataProvider providesMaliciousFiles
	 */
	public function testReadsLittleOfMaliciousFiles(string $content): void {
		$reads = 0;
		$file = $this->makeFile($content, function ($stream) use (&$reads) {
			return CallbackWrapper::wrap($stream, function () use (&$reads) {
				$reads++;
			});
		});

		$this->assertFalse((new Raw())->getThumbnail($file, 32, 32, false));
		$this->assertLessThan(1000, $reads);
	}
}
