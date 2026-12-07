export function createLoginSelfie(options = {}) {
    const navigatorObject = options.navigatorObject ?? globalThis.navigator;
    const windowObject = options.windowObject ?? globalThis.window;
    const uploadForm = options.uploadForm ?? ((form, callbacks) => {
        const request = new XMLHttpRequest();
        request.open('POST', form.action);
        request.upload.addEventListener('progress', event => {
            if (event.lengthComputable) {
                callbacks.onProgress(Math.round(event.loaded / event.total * 100));
            }
        });
        request.upload.addEventListener('load', callbacks.onUploaded);
        request.addEventListener('load', () => {
            if (request.status >= 400) {
                callbacks.onError(request.status);
            } else if (request.responseURL) {
                windowObject.location.assign(request.responseURL);
            } else {
                callbacks.onError(request.status);
            }
        });
        request.addEventListener('error', callbacks.onNetworkError);
        request.send(new FormData(form));
    });

    return {
        cameraCaptured: Boolean(options.cameraCaptured),
        stream: null,
        ready: false,
        photoData: '',
        submitting: false,
        facingMode: 'user',
        deviceKey: '',
        consentChecked: false,
        cameraPermission: 'unknown',
        manualFallbackAvailable: options.cameraFailure === 'capture_failed',
        message: '',

        init() {
            try {
                this.deviceKey = windowObject.localStorage.getItem('salonos-attendance-device') || '';
                if (!this.deviceKey) {
                    const bytes = new Uint8Array(16);
                    windowObject.crypto.getRandomValues(bytes);
                    bytes[6] = (bytes[6] & 15) | 64;
                    bytes[8] = (bytes[8] & 63) | 128;
                    const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
                    this.deviceKey = `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
                    windowObject.localStorage.setItem('salonos-attendance-device', this.deviceKey);
                }
            } catch (error) {
                this.message = 'This browser cannot save a device registration. Enable site storage or contact an administrator.';
            }

            if (!this.cameraCaptured) this.refreshPermissions();
        },

        async refreshPermissions() {
            if (navigatorObject.permissions?.query) {
                try {
                    const permission = await navigatorObject.permissions.query({ name: 'camera' });
                    this.cameraPermission = permission.state;
                    permission.onchange = () => {
                        this.cameraPermission = permission.state;
                        if (permission.state === 'denied') this.manualFallbackAvailable = true;
                        this.message = permission.state === 'denied'
                            ? this.permissionInstructions()
                            : 'Camera permission status updated.';
                    };
                } catch (error) {
                    this.cameraPermission = 'unknown';
                }
            }

            this.message = this.cameraPermission === 'denied'
                ? this.permissionInstructions()
                : 'Enable the camera when you are ready to capture a selfie.';
            if (this.cameraPermission === 'denied') this.manualFallbackAvailable = true;
        },

        permissionInstructions() {
            return 'Camera access is blocked. Allow camera access in your browser settings, or use the manual fallback below and explain the issue.';
        },

        async startCamera() {
            this.photoData = '';
            this.ready = false;
            this.$refs?.form?.setAttribute('data-pwa-dirty', 'true');

            if (!navigatorObject.mediaDevices?.getUserMedia) {
                this.$refs?.form?.removeAttribute('data-pwa-dirty');
                this.message = 'Camera capture is unavailable in this browser. You may use the manual fallback.';
                this.manualFallbackAvailable = true;
                return;
            }

            try {
                this.message = 'Opening camera…';
                this.stream = await navigatorObject.mediaDevices.getUserMedia({
                    video: {
                        facingMode: { ideal: this.facingMode },
                        width: { ideal: 720 },
                        height: { ideal: 960 },
                    },
                    audio: false,
                });
                this.cameraPermission = 'granted';
                this.$refs.video.srcObject = this.stream;
                this.ready = true;
                this.message = 'Camera ready. Capture a selfie.';
            } catch (error) {
                this.$refs?.form?.removeAttribute('data-pwa-dirty');
                this.cameraPermission = error?.name === 'NotAllowedError' ? 'denied' : this.cameraPermission;
                this.message = error?.name === 'NotAllowedError'
                    ? this.permissionInstructions()
                    : 'Camera is unavailable. Check the device camera and retry, or use manual fallback.';
                this.manualFallbackAvailable = true;
            }
        },

        async switchCamera() {
            this.facingMode = this.facingMode === 'user' ? 'environment' : 'user';
            this.stopCamera();
            await this.startCamera();
        },

        capture() {
            if (!this.ready) return;

            try {
                const video = this.$refs.video;
                const canvas = this.$refs.canvas;
                canvas.width = video.videoWidth || 720;
                canvas.height = video.videoHeight || 960;
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                this.photoData = canvas.toDataURL('image/jpeg', 0.82);
                this.message = 'Selfie captured. Submit it for secure saving.';
                this.stopCamera();
            } catch (error) {
                this.message = 'Photo capture failed. Retry or use manual fallback.';
                this.manualFallbackAvailable = true;
            }
        },

        async submitCheckIn(event) {
            if (this.submitting) return;
            if (!this.photoData || !this.consentChecked) {
                this.message = 'Capture a selfie and provide consent before submitting attendance.';
                return;
            }

            this.submitting = true;
            this.message = 'Uploading selfie…';
            uploadForm(event.target, {
                onProgress: percent => { this.message = `Uploading selfie (${percent}%)…`; },
                onUploaded: () => { this.message = 'Upload complete. Waiting for secure server confirmation…'; },
                onError: status => {
                    this.submitting = false;
                    this.message = status === 413
                        ? 'Photo is too large. Retake it and retry.'
                        : 'Server could not save the photo. Retry or use manual fallback.';
                    this.manualFallbackAvailable = true;
                },
                onNetworkError: () => {
                    this.submitting = false;
                    this.message = 'Upload failed before server confirmation. Retry or use manual fallback.';
                    this.manualFallbackAvailable = true;
                },
            });
        },

        retake() {
            this.startCamera();
        },

        stopCamera() {
            if (this.stream) {
                this.stream.getTracks().forEach(track => track.stop());
                this.stream = null;
            }
            this.ready = false;
        },
    };
}
