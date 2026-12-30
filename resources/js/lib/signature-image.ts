const BLANK_CANVAS_ALPHA = 30;
const OPAQUE_CANVAS_ALPHA = 223;
const NEAR_WHITE = 245;
const PADDING = 2;

function isBlankPixel(data: Uint8ClampedArray, index: number): boolean {
    const alpha = data[index + 3] ?? 0;
    if (alpha <= BLANK_CANVAS_ALPHA) {
        return true;
    }

    const red = data[index] ?? 0;
    const green = data[index + 1] ?? 0;
    const blue = data[index + 2] ?? 0;

    return (
        alpha >= OPAQUE_CANVAS_ALPHA &&
        red >= NEAR_WHITE &&
        green >= NEAR_WHITE &&
        blue >= NEAR_WHITE
    );
}

export function trimSignatureImageDataUrl(
    image: HTMLImageElement,
): string | null {
    const width = image.naturalWidth;
    const height = image.naturalHeight;
    if (width < 1 || height < 1) {
        return null;
    }

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d', { willReadFrequently: true });
    if (!context) {
        return null;
    }

    context.drawImage(image, 0, 0);
    const pixels = context.getImageData(0, 0, width, height).data;

    let minX = width;
    let minY = height;
    let maxX = -1;
    let maxY = -1;

    for (let y = 0; y < height; y += 1) {
        for (let x = 0; x < width; x += 1) {
            const index = (y * width + x) * 4;
            if (isBlankPixel(pixels, index)) {
                continue;
            }

            minX = Math.min(minX, x);
            minY = Math.min(minY, y);
            maxX = Math.max(maxX, x);
            maxY = Math.max(maxY, y);
        }
    }

    if (maxX < 0) {
        return null;
    }

    minX = Math.max(0, minX - PADDING);
    minY = Math.max(0, minY - PADDING);
    maxX = Math.min(width - 1, maxX + PADDING);
    maxY = Math.min(height - 1, maxY + PADDING);

    const cropWidth = maxX - minX + 1;
    const cropHeight = maxY - minY + 1;
    if (cropWidth === width && cropHeight === height) {
        return null;
    }

    const cropped = document.createElement('canvas');
    cropped.width = cropWidth;
    cropped.height = cropHeight;
    const croppedContext = cropped.getContext('2d');
    if (!croppedContext) {
        return null;
    }

    croppedContext.drawImage(
        canvas,
        minX,
        minY,
        cropWidth,
        cropHeight,
        0,
        0,
        cropWidth,
        cropHeight,
    );

    return cropped.toDataURL('image/png');
}
