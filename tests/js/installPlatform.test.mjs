import test from 'node:test';
import assert from 'node:assert/strict';
import { installPlatform } from '../../resources/js/lib/installPlatform.js';

test('Android phones and tablets', () => {
    assert.equal(installPlatform('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36', 5), 'android');
});

test('iPhone, and iPad that reports itself as a Mac', () => {
    assert.equal(installPlatform('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1', 5), 'ios');
    assert.equal(installPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.1 Safari/605.1.15', 5), 'ios');
});

test('Windows and a real Mac are desktop', () => {
    assert.equal(installPlatform('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36', 0), 'desktop');
    assert.equal(installPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131 Safari/537.36', 0), 'desktop');
});
