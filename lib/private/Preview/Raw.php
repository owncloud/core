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

namespace OC\Preview;

use OC\Image\ImagickFactory;
use OC\Preview;
use OCP\Files\File;

/**
 * Camera raw files (.nef, .cr2, .cr3, .arw, .dng, ...).
 *
 * Developing the sensor data takes seconds, but cameras also embed JPEG
 * renditions of the picture. Where these are easy to find, the best suited one
 * is used. The sensor data is only developed - by ImageMagick's LibRaw-based
 * DNG coder - when there is no such JPEG, or when all of them are too small.
 *
 * Embedded JPEGs are looked for in:
 *  - TIFF-based files: ARW, CR2, DNG, NEF, NRW, PEF, SRW, ...
 *  - RW2 and RWL, which differ from TIFF only slightly
 *  - RAF
 *  - CR3
 */
class Raw extends Bitmap {
	/**
	 * An embedded JPEG smaller than requested is still used, if it is at least
	 * this large in proportion. OC\Preview always asks for the maximum size,
	 * 2048x2048 by default, while many cameras embed about 1600x1080.
	 */
	private const MIN_COVERAGE = 0.75;

	/** Give up after this many IFDs, boxes or JPEG segments: the file may be malicious */
	private const MAX_PARTS = 100;

	/** Ignore IFDs with more entries than this: real ones have about 50 */
	private const MAX_IFD_ENTRIES = 1000;

	private const TAG_RW2_JPEG = 0x2E;
	private const TAG_COMPRESSION = 0x103;
	private const TAG_STRIP_OFFSETS = 0x111;
	private const TAG_ORIENTATION = 0x112;
	private const TAG_STRIP_BYTE_COUNTS = 0x117;
	private const TAG_SUB_IFDS = 0x14A;
	private const TAG_JPEG_OFFSET = 0x201;
	private const TAG_JPEG_LENGTH = 0x202;

	/** The box with Canon's metadata in CR3 files */
	private const CR3_METADATA = "uuid\x85\xC0\xB6\x87\x82\x0F\x11\xE0\x81\x11\xF4\xCE\x46\x2B\x6A\x48";

	/**
	 * {@inheritDoc}
	 */
	public function getMimeType() {
		return '/image\/x-dcraw/';
	}

	protected function getImagickFormat(string $mimeType): string {
		# All raw formats share one coder, and LibRaw identifies the actual format
		# by content. image/x-dcraw does not tell them apart anyway.
		return 'DNG';
	}

	/**
	 * The DNG coder reports the orientation, but does not apply it
	 */
	protected function beforeResize(\Imagick $bp): void {
		$bp->autoOrient();
	}

	/**
	 * {@inheritDoc}
	 */
	public function getThumbnail(File $file, $maxX, $maxY, $scalingUp) {
		return $this->getEmbeddedPreview($file, (int)$maxX, (int)$maxY)
			?? parent::getThumbnail($file, $maxX, $maxY, $scalingUp);
	}

	/**
	 * @return \OC_Image|null null, if no embedded JPEG is good enough
	 */
	private function getEmbeddedPreview(File $file, int $maxX, int $maxY): ?\OC_Image {
		# Little of the file is read here, so its size does not matter - except that
		# some remote storages fetch all of it, when it is opened
		if (Preview::isImageFileSizeTooBig($file) && !$file->getStorage()->isLocal()) {
			return null;
		}
		$stream = $file->fopen('r');
		if (!\is_resource($stream)) {
			return null;
		}

		try {
			[$orientation, $jpegs] = $this->findJpegs($stream);
			if ($orientation < 1 || $orientation > 8) {
				$orientation = \Imagick::ORIENTATION_TOPLEFT;
			}
			# The limits are for the upright picture, but the JPEGs are as stored.
			# Orientations from 5 on involve a quarter turn.
			$jpeg = $orientation < 5
				? $this->chooseJpeg($stream, $jpegs, $maxX, $maxY)
				: $this->chooseJpeg($stream, $jpegs, $maxY, $maxX);
			if ($jpeg === null) {
				return null;
			}
			$content = $this->readAt($stream, $jpeg['offset'], $jpeg['length']);
			if ($content === null) {
				return null;
			}

			$bp = ImagickFactory::create();
			# libjpeg can shrink a picture while decoding it, which is much faster than
			# resizing. This is only a hint: the result is never smaller than asked for.
			if ($jpeg['coverage'] >= 2) {
				$bp->setOption('jpeg:size', \sprintf(
					'%dx%d',
					\ceil($jpeg['width'] / $jpeg['coverage']),
					\ceil($jpeg['height'] / $jpeg['coverage'])
				));
			}
			# Pin the coder for the reasons given in Bitmap::getResizedPreview()
			$bp->setFormat('JPEG');
			$bp->readImageBlob($content);

			$bp->setImageOrientation($orientation);
			$bp->autoOrient();
			if ($bp->getImageWidth() > $maxX || $bp->getImageHeight() > $maxY) {
				$bp->resizeImage($maxX, $maxY, \Imagick::FILTER_LANCZOS, 1, true);
			}

			# OC_Image decodes this right away: do not waste time compressing it well
			$bp->setOption('png:compression-level', '1');
			$bp->setImageFormat('png');
			$bp->setFormat('png');

			$image = new \OC_Image();
			$image->loadFromData((string)$bp);
			return $image->valid() ? $image : null;
		} catch (\Exception $e) {
			# A bad embedded JPEG does not mean that the sensor data is bad too
			return null;
		} finally {
			\fclose($stream);
		}
	}

	/**
	 * Chooses the smallest JPEG that covers the requested size, or else the
	 * largest one, unless it is too small.
	 *
	 * @param resource $stream
	 * @param array[] $jpegs offset and length of each
	 * @return array|null offset, length, width, height, and how many times it
	 *   covers the requested size
	 */
	private function chooseJpeg($stream, array $jpegs, int $maxX, int $maxY): ?array {
		# Whatever the size of the raw file, this is the image that gets decoded
		$maxLength = \OC::$server->getConfig()->getSystemValue('preview_max_filesize_image', 50);
		$best = ['coverage' => 0];
		foreach ($jpegs as $jpeg) {
			if ($maxLength !== -1 && $jpeg['length'] > $maxLength * 1024 * 1024) {
				continue;
			}
			$size = $this->getJpegSize($stream, $jpeg['offset']);
			if ($size === null) {
				continue;
			}
			$coverage = \max($size['width'] / $maxX, $size['height'] / $maxY);
			if ($best['coverage'] < 1 ? $coverage > $best['coverage'] : $coverage >= 1 && $coverage < $best['coverage']) {
				$best = $jpeg + $size + ['coverage' => $coverage];
			}
		}
		return $best['coverage'] >= self::MIN_COVERAGE ? $best : null;
	}

	/**
	 * Finds the embedded JPEGs and the orientation that applies to them.
	 *
	 * @param resource $stream
	 * @return array orientation, or null, and the list of JPEGs
	 */
	private function findJpegs($stream): array {
		$header = $this->readAt($stream, 0, 92);
		if ($header === null) {
			return [null, []];
		}

		if (\substr($header, 0, 15) === 'FUJIFILMCCD-RAW') {
			$jpeg = \unpack('Noffset/Nlength', $header, 84);
			# It starts with the EXIF data: a TIFF structure, preceded by 12 bytes
			# of markers. That includes a thumbnail.
			[$orientation, $jpegs] = $this->findJpegsInTiff($stream, $jpeg['offset'] + 12);
			return [$orientation, \array_merge([$jpeg], $jpegs)];
		}

		if (\substr($header, 4, 8) === 'ftypcrx ') {
			# The first track is the full-size JPEG, always a single sample
			$table = ['moov', 'trak', 'mdia', 'minf', 'stbl'];
			$size = $this->findBox($stream, [...$table, 'stsz']);
			$offset = $this->findBox($stream, [...$table, 'co64']);
			$tiff = $this->findBox($stream, ['moov', self::CR3_METADATA, 'CMT1']);
			$size = $size === null ? null : $this->readAt($stream, $size + 4, 12);
			$offset = $offset === null ? null : $this->readAt($stream, $offset + 8, 8);
			if ($size === null || $offset === null || $tiff === null) {
				return [null, []];
			}
			# Either the size of all samples, or 0, followed by a list of sizes
			$size = \unpack('Nall/Ncount/Nfirst', $size);
			$jpeg = ['offset' => \unpack('J', $offset)[1], 'length' => $size['all'] ?: $size['first']];
			return [$this->findJpegsInTiff($stream, $tiff)[0], [$jpeg]];
		}

		return $this->findJpegsInTiff($stream, 0);
	}

	/**
	 * @param resource $stream
	 * @param int $base where the TIFF structure starts, its offsets are relative to that
	 * @return array the same as findJpegs()
	 */
	private function findJpegsInTiff($stream, int $base): array {
		$header = $this->readAt($stream, $base, 8);
		switch (\substr($header ?? '', 0, 4)) {
			case "II*\0":
			case "IIU\0": # RW2 and RWL
				$short = 'v';
				$long = 'V';
				break;
			case "MM\0*":
				$short = 'n';
				$long = 'N';
				break;
			default:
				return [null, []];
		}

		$ifds = [\unpack($long, $header, 4)[1]];
		$jpegs = [];
		$orientation = null;

		# The list grows, as the IFDs refer to others
		for ($n = 0; $n < \count($ifds); $n++) {
			$offset = $ifds[$n];
			$count = $this->readAt($stream, $base + $offset, 2);
			if ($count === null) {
				continue;
			}
			$count = \unpack($short, $count)[1];
			if ($count > self::MAX_IFD_ENTRIES) {
				continue;
			}
			$ifd = $this->readAt($stream, $base + $offset + 2, $count * 12 + 4);
			if ($ifd === null) {
				continue;
			}

			$tags = [];
			for ($i = 0; $i < $count; $i++) {
				$entry = \unpack("{$short}tag/{$short}type/{$long}count", $ifd, $i * 12);
				$entry['value'] = \unpack($entry['type'] === 3 ? $short : $long, $ifd, $i * 12 + 8)[1];
				$tags[$entry['tag']] = $entry;
			}
			# Several sub-IFDs are referred to with a list of their offsets
			$next = [\unpack($long, $ifd, $count * 12)[1]];
			$subIfds = $tags[self::TAG_SUB_IFDS] ?? null;
			if (($subIfds['count'] ?? 0) > 1) {
				$subIfds = $this->readAt($stream, $base + $subIfds['value'], 4 * \min($subIfds['count'], self::MAX_PARTS));
				\array_push($next, ...\unpack("$long*", $subIfds ?? ''));
			} elseif ($subIfds !== null) {
				$next[] = $subIfds['value'];
			}
			foreach ($next as $offset) {
				if ($offset !== 0 && \count($ifds) < self::MAX_PARTS && !\in_array($offset, $ifds, true)) {
					$ifds[] = $offset;
				}
			}

			if (isset($tags[self::TAG_RW2_JPEG])) {
				$jpegs[] = [
					'offset' => $base + $tags[self::TAG_RW2_JPEG]['value'],
					'length' => $tags[self::TAG_RW2_JPEG]['count'],
				];
			}
			# None of the rest are lists, except the strips of pictures not suitable here
			$tags = \array_column(\array_filter($tags, function (array $entry): bool {
				return $entry['count'] === 1;
			}), 'value', 'tag');

			# The first IFD's orientation applies to the whole file
			$orientation ??= $tags[self::TAG_ORIENTATION] ?? \Imagick::ORIENTATION_TOPLEFT;

			if (isset($tags[self::TAG_JPEG_OFFSET], $tags[self::TAG_JPEG_LENGTH])) {
				$jpegs[] = [
					'offset' => $base + $tags[self::TAG_JPEG_OFFSET],
					'length' => $tags[self::TAG_JPEG_LENGTH],
				];
			} elseif (\in_array($tags[self::TAG_COMPRESSION] ?? 0, [6, 7], true)
				&& isset($tags[self::TAG_STRIP_OFFSETS], $tags[self::TAG_STRIP_BYTE_COUNTS])
			) {
				$jpegs[] = [
					'offset' => $base + $tags[self::TAG_STRIP_OFFSETS],
					'length' => $tags[self::TAG_STRIP_BYTE_COUNTS],
				];
			}
		}
		return [$orientation, $jpegs];
	}

	/**
	 * Finds a box in an ISO base media file, such as CR3.
	 *
	 * @param resource $stream
	 * @param string[] $path types of the nested boxes, the first of each type is
	 *   used. For the uuid type the identifier must follow.
	 * @return int|null offset of the innermost box' content
	 */
	private function findBox($stream, array $path): ?int {
		$offset = 0;
		$end = PHP_INT_MAX;
		for ($i = 0; $i < self::MAX_PARTS && $offset < $end; $i++) {
			$header = $this->readAt($stream, $offset, 8);
			if ($header === null) {
				return null;
			}
			$length = \unpack('N', $header)[1];
			if ($length < 8) {
				# Longer than 4GB, or extends to the end of file: not used for metadata
				return null;
			}
			$type = $path[0];
			if ($this->readAt($stream, $offset + 4, \strlen($type)) !== $type) {
				$offset += $length;
				continue;
			}
			\array_shift($path);
			$end = $offset + $length;
			$offset += 4 + \strlen($type);
			if (!$path) {
				return $offset;
			}
		}
		return null;
	}

	/**
	 * Returns the dimensions of the JPEG at the given offset. Returns null, if
	 * there is no JPEG there, or if it is not of a kind meant for display: raw
	 * formats also use JPEG's lossless variety for the sensor data.
	 *
	 * @param resource $stream
	 */
	private function getJpegSize($stream, int $offset): ?array {
		if ($this->readAt($stream, $offset, 2) !== "\xFF\xD8") {
			return null;
		}
		$offset += 2;
		for ($i = 0; $i < self::MAX_PARTS; $i++) {
			$segment = $this->readAt($stream, $offset, 9);
			if ($segment === null || $segment[0] !== "\xFF") {
				return null;
			}
			$marker = \ord($segment[1]);
			# baseline, extended sequential and progressive frames
			if ($marker >= 0xC0 && $marker <= 0xC2) {
				$size = \unpack('nheight/nwidth', $segment, 5);
				return $size['width'] > 0 && $size['height'] > 0 ? $size : null;
			}
			# any other kind of a frame, or the picture data without a frame
			if (($marker >= 0xC3 && $marker <= 0xCF && $marker !== 0xC4 && $marker !== 0xCC) || $marker === 0xDA) {
				return null;
			}
			$offset += 2 + \unpack('n', $segment, 2)[1];
		}
		return null;
	}

	/**
	 * Not using fread(), because it may return less than asked for: File::fopen()
	 * returns wrapped streams, which PHP reads in chunks.
	 *
	 * @param resource $stream
	 * @return string|null null, unless exactly $length bytes could be read
	 */
	private function readAt($stream, int $offset, int $length): ?string {
		if (@\fseek($stream, $offset) !== 0) {
			return null;
		}
		$data = \stream_get_contents($stream, $length);
		return $data !== false && \strlen($data) === $length ? $data : null;
	}
}
