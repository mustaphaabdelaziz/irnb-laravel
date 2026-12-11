// Which install steps to show first. Pure, for node --test.
// iPadOS Safari reports "Macintosh" — a Mac with a touch screen is an iPad.
export function installPlatform(userAgent, maxTouchPoints = 0) {
    const ua = String(userAgent ?? '');
    if (/Android/i.test(ua)) return 'android';
    if (/iPhone|iPad|iPod/i.test(ua) || (/Macintosh/i.test(ua) && maxTouchPoints > 1)) return 'ios';
    return 'desktop';
}
