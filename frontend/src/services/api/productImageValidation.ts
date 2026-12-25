export const PRODUCT_IMAGE_MAX_BYTES = 2 * 1024 * 1024;
export const PRODUCT_IMAGE_MIN_DIMENSION = 1;
export const PRODUCT_IMAGE_MAX_DIMENSION = 4096;

export const PRODUCT_IMAGE_ALLOWED_MIME_TYPES = [
  'image/jpeg',
  'image/png',
  'image/webp',
] as const;

type AllowedImageMime = (typeof PRODUCT_IMAGE_ALLOWED_MIME_TYPES)[number];

type ImageDimensions = {
  width: number;
  height: number;
};

type DetectedImageHeader = ImageDimensions & {
  mime: AllowedImageMime;
};

function readPngDimensions(bytes: Uint8Array): ImageDimensions | null {
  if (
    bytes.length < 24 ||
    bytes[0] !== 0x89 ||
    bytes[1] !== 0x50 ||
    bytes[2] !== 0x4e ||
    bytes[3] !== 0x47 ||
    bytes[4] !== 0x0d ||
    bytes[5] !== 0x0a ||
    bytes[6] !== 0x1a ||
    bytes[7] !== 0x0a ||
    bytes[12] !== 0x49 ||
    bytes[13] !== 0x48 ||
    bytes[14] !== 0x44 ||
    bytes[15] !== 0x52
  ) {
    return null;
  }

  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  return {
    width: view.getUint32(16, false),
    height: view.getUint32(20, false),
  };
}

function readJpegDimensions(bytes: Uint8Array): ImageDimensions | null {
  if (bytes.length < 4 || bytes[0] !== 0xff || bytes[1] !== 0xd8) {
    return null;
  }

  let offset = 2;
  while (offset + 3 < bytes.length) {
    if (bytes[offset] !== 0xff) {
      offset += 1;
      continue;
    }

    while (offset < bytes.length && bytes[offset] === 0xff) {
      offset += 1;
    }

    if (offset >= bytes.length) {
      break;
    }

    const marker = bytes[offset];
    offset += 1;

    // Standalone markers without length
    if (marker === 0xd8 || marker === 0xd9 || (marker >= 0xd0 && marker <= 0xd7)) {
      continue;
    }

    if (offset + 1 >= bytes.length) {
      break;
    }

    const segmentLength = (bytes[offset] << 8) | bytes[offset + 1];
    if (segmentLength < 2 || offset + segmentLength > bytes.length) {
      break;
    }

    const isSofMarker =
      (marker >= 0xc0 && marker <= 0xc3) ||
      (marker >= 0xc5 && marker <= 0xc7) ||
      (marker >= 0xc9 && marker <= 0xcb) ||
      (marker >= 0xcd && marker <= 0xcf);

    if (isSofMarker && segmentLength >= 7) {
      const height = (bytes[offset + 3] << 8) | bytes[offset + 4];
      const width = (bytes[offset + 5] << 8) | bytes[offset + 6];
      return { width, height };
    }

    offset += segmentLength;
  }

  return null;
}

function readWebpDimensions(bytes: Uint8Array): ImageDimensions | null {
  if (
    bytes.length < 25 ||
    bytes[0] !== 0x52 ||
    bytes[1] !== 0x49 ||
    bytes[2] !== 0x46 ||
    bytes[3] !== 0x46 ||
    bytes[8] !== 0x57 ||
    bytes[9] !== 0x45 ||
    bytes[10] !== 0x42 ||
    bytes[11] !== 0x50
  ) {
    return null;
  }

  const chunkType = String.fromCharCode(bytes[12], bytes[13], bytes[14], bytes[15]);
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);

  if (chunkType === 'VP8X' && bytes.length >= 30) {
    const width = 1 + (bytes[24] | (bytes[25] << 8) | (bytes[26] << 16));
    const height = 1 + (bytes[27] | (bytes[28] << 8) | (bytes[29] << 16));
    return { width, height };
  }

  if (chunkType === 'VP8L' && bytes.length >= 25 && bytes[20] === 0x2f) {
    const bits = view.getUint32(21, true);
    const width = (bits & 0x3fff) + 1;
    const height = ((bits >> 14) & 0x3fff) + 1;
    return { width, height };
  }

  if (chunkType === 'VP8 ' && bytes.length >= 30 && bytes[23] === 0x9d && bytes[24] === 0x01 && bytes[25] === 0x2a) {
    const width = view.getUint16(26, true) & 0x3fff;
    const height = view.getUint16(28, true) & 0x3fff;
    return { width, height };
  }

  return null;
}

function detectBinarySignatureMime(bytes: Uint8Array): AllowedImageMime | null {
  if (
    bytes.length >= 8 &&
    bytes[0] === 0x89 &&
    bytes[1] === 0x50 &&
    bytes[2] === 0x4e &&
    bytes[3] === 0x47 &&
    bytes[4] === 0x0d &&
    bytes[5] === 0x0a &&
    bytes[6] === 0x1a &&
    bytes[7] === 0x0a
  ) {
    return 'image/png';
  }

  if (bytes.length >= 3 && bytes[0] === 0xff && bytes[1] === 0xd8 && bytes[2] === 0xff) {
    return 'image/jpeg';
  }

  if (
    bytes.length >= 12 &&
    bytes[0] === 0x52 &&
    bytes[1] === 0x49 &&
    bytes[2] === 0x46 &&
    bytes[3] === 0x46 &&
    bytes[8] === 0x57 &&
    bytes[9] === 0x45 &&
    bytes[10] === 0x42 &&
    bytes[11] === 0x50
  ) {
    return 'image/webp';
  }

  return null;
}

function readBinaryHeaderInfo(
  bytes: Uint8Array,
): DetectedImageHeader | null {
  const png = readPngDimensions(bytes);
  if (png) {
    return { mime: 'image/png', ...png };
  }

  const jpeg = readJpegDimensions(bytes);
  if (jpeg) {
    return { mime: 'image/jpeg', ...jpeg };
  }

  const webp = readWebpDimensions(bytes);
  if (webp) {
    return { mime: 'image/webp', ...webp };
  }

  return null;
}

function readImageDimensionsViaElement(
  file: File,
): Promise<ImageDimensions | null> {
  if (
    typeof Image === 'undefined' ||
    typeof URL === 'undefined' ||
    typeof URL.createObjectURL !== 'function'
  ) {
    return Promise.resolve(null);
  }

  return new Promise((resolve) => {
    const objectUrl = URL.createObjectURL(file);
    const img = new Image();

    const finish = (result: ImageDimensions | null) => {
      URL.revokeObjectURL(objectUrl);
      resolve(result);
    };

    img.onload = () => {
      finish({ width: img.naturalWidth, height: img.naturalHeight });
    };
    img.onerror = () => {
      finish(null);
    };
    img.src = objectUrl;
  });
}

async function readFileBytes(file: File): Promise<Uint8Array | null> {
  if (typeof file.arrayBuffer === 'function') {
    const buffer = await file.arrayBuffer();
    return new Uint8Array(buffer);
  }

  return null;
}

function looksLikeSvgBytes(bytes: Uint8Array): boolean {
  const sample = new TextDecoder('utf-8', { fatal: false })
    .decode(bytes.subarray(0, 512))
    .replace(/^\uFEFF/, '')
    .trimStart();

  return (
    /^<svg[\s>]/i.test(sample) ||
    (sample.startsWith('<?xml') && /<svg[\s>]/i.test(sample))
  );
}

export async function validateProductImageFile(
  file: File,
): Promise<string | null> {
  if (file.size <= 0) {
    return 'The selected image file is empty.';
  }

  const normalizedType = file.type.trim().toLowerCase();
  if (normalizedType.includes('svg') || /\.svg$/i.test(file.name.trim())) {
    return 'SVG images are not supported. Select a JPEG, PNG, or WebP image.';
  }

  const isAllowedMime = (
    PRODUCT_IMAGE_ALLOWED_MIME_TYPES as readonly string[]
  ).includes(normalizedType);

  if (!isAllowedMime) {
    return 'Only JPEG, PNG, and WebP images are supported.';
  }

  if (file.size > PRODUCT_IMAGE_MAX_BYTES) {
    return 'The selected image must not exceed 2 MB.';
  }

  const bytes = await readFileBytes(file);
  if (!bytes) {
    return 'The selected file could not be read as a valid JPEG, PNG, or WebP image.';
  }

  if (looksLikeSvgBytes(bytes)) {
    return 'SVG images are not supported. Select a JPEG, PNG, or WebP image.';
  }

  const headerInfo = readBinaryHeaderInfo(bytes);
  const actualMime = headerInfo?.mime ?? detectBinarySignatureMime(bytes);

  if (!actualMime) {
    return 'The selected file could not be read as a valid JPEG, PNG, or WebP image.';
  }

  if (actualMime !== normalizedType) {
    return 'The selected file content does not match its declared image type. Select a valid JPEG, PNG, or WebP image.';
  }

  const dimensions: ImageDimensions | null = headerInfo
    ? { width: headerInfo.width, height: headerInfo.height }
    : await readImageDimensionsViaElement(file);

  if (!dimensions) {
    return 'The selected file could not be read as a valid JPEG, PNG, or WebP image.';
  }

  if (
    dimensions.width < PRODUCT_IMAGE_MIN_DIMENSION ||
    dimensions.height < PRODUCT_IMAGE_MIN_DIMENSION ||
    dimensions.width > PRODUCT_IMAGE_MAX_DIMENSION ||
    dimensions.height > PRODUCT_IMAGE_MAX_DIMENSION
  ) {
    return 'Image dimensions must be between 1x1 and 4096x4096 pixels.';
  }

  return null;
}
