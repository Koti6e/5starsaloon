import test from 'node:test';
import assert from 'node:assert/strict';
import { createLoginSelfie } from '../../resources/js/attendance.js';

function harness(state = 'prompt') {
    const storage = new Map();
    const permission = { state, onchange: null };
    const calls = { permissionQueries: 0, camera: 0, geolocation: 0 };
    const uploads = [];
    const navigatorObject = {
        permissions: { async query() { calls.permissionQueries += 1; return permission; } },
        mediaDevices: { async getUserMedia() { calls.camera += 1; return { getTracks: () => [{ stop() {} }] }; } },
    };
    const windowObject = {
        localStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value) },
        crypto: { getRandomValues: bytes => bytes.fill(3) }, addEventListener() {},
    };
    const component = createLoginSelfie({
        navigatorObject, windowObject,
        uploadForm: (form, callbacks) => uploads.push(callbacks),
    });
    component.$refs = { video: {}, canvas: {} };
    return { component, calls, permission, uploads };
}

test('camera permission state is read without opening the camera until staff request it', async () => {
    const { component, calls } = harness();
    await component.refreshPermissions();
    assert.equal(component.cameraPermission, 'prompt');
    assert.equal(calls.camera, 0);
    assert.equal(calls.geolocation, 0);
    await component.startCamera();
    assert.equal(calls.camera, 1);
    assert.equal(component.ready, true);
});

test('denied or unavailable camera presents a manual fallback', async () => {
    const { component } = harness('denied');
    await component.refreshPermissions();
    assert.equal(component.manualFallbackAvailable, true);
    assert.match(component.message, /Camera access is blocked/);
    const unsupported = createLoginSelfie({ navigatorObject: {}, windowObject: {}, uploadForm() {} });
    await unsupported.startCamera();
    assert.equal(unsupported.manualFallbackAvailable, true);
});

test('failed upload leaves camera verification retryable and offers the manual fallback', async () => {
    const { component, uploads } = harness('granted');
    component.photoData = 'data:image/jpeg;base64,photo';
    component.consentChecked = true;
    const form = {};
    await component.submitCheckIn({ target: form });
    uploads[0].onNetworkError();
    assert.equal(component.submitting, false);
    assert.equal(component.manualFallbackAvailable, true);
    assert.match(component.message, /Upload failed/);
    await component.submitCheckIn({ target: form });
    assert.equal(uploads.length, 2);
});

test('revoked camera permission state updates recovery guidance', async () => {
    const { component, permission } = harness('granted');
    await component.refreshPermissions();
    permission.state = 'denied';
    permission.onchange();
    assert.equal(component.cameraPermission, 'denied');
    assert.equal(component.manualFallbackAvailable, true);
});

test('camera switching requests the alternate facing mode and stops the prior stream', async () => {
    const constraints = [];
    let stopped = 0;
    const navigatorObject = { mediaDevices: { async getUserMedia(value) { constraints.push(value); return { getTracks: () => [{ stop() { stopped++; } }] }; } } };
    const component = createLoginSelfie({ navigatorObject, windowObject: {} });
    component.$refs = { video: {} };
    await component.startCamera();
    await component.switchCamera();
    assert.equal(constraints[0].video.facingMode.ideal, 'user');
    assert.equal(constraints[1].video.facingMode.ideal, 'environment');
    assert.equal(stopped, 1);
    assert.equal(component.ready, true);
});

test('completed daily camera status skips permission checks', () => {
    const { calls } = harness();
    const component = createLoginSelfie({ cameraCaptured: true, navigatorObject: { permissions: { async query() { calls.permissionQueries += 1; } } }, windowObject: {} });
    component.init();
    assert.equal(calls.permissionQueries, 0);
});
