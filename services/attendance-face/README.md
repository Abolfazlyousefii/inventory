# Admin-only DeepFace pilot

Scope: only active ERP administrators, own reference only. This is a pilot, not payroll attendance.

Engine: DeepFace 0.0.99, SFace/cosine with OpenCV detection; MiniVision Fasnet passive anti-spoofing. Exactly one detected face and live score >=0.90 are required. No attribute, age, gender, ethnicity or emotion analysis.

Licenses: DeepFace MIT; SFace model from OpenCV Zoo Apache-2.0; MiniVision Silent-Face-Anti-Spoofing Apache-2.0. Model provenance and download hashes must be retained for each deployed version. See upstream licenses; no InsightFace research-only weights used.

The API is private, bearer-authenticated, loopback-only by default and serializes inference. Bind to 127.0.0.1:8012. Configure Laravel ATTENDANCE_FACE_URL and ATTENDANCE_FACE_KEY via private environment. Use the same key on worker; never put it in JavaScript. HTTPS or a private tunnel is required for separate machines. Never expose the worker as a public unauthenticated service.

Windows local runner: `./services/attendance-face/start-local.ps1` uses the isolated environment under storage/app/private. Install requirements there first. Stop the worker process to stop the service.

Reference images: encrypted with Laravel APP_KEY on local/private disk; expire after 7 days and are removed on next access, with an explicit delete action. Live images only pass in-memory to the private engine and are not retained. Demo event metadata is cached for 24 hours, max 50 entries; activity log records only enrollment/deletion/verified direction, no images or embeddings. Existing activity-log retention applies to those audit events.

Enrollment is self-service for the administrator pilot only. A shared administrator account can re-enroll another face: this does NOT establish verified staff identity. Before employee rollout require supervised enrollment, immutable approvals and a calibrated false-accept/false-reject evaluation with actual staff and spoof trials. Current passive anti-spoofing is not certified replay/deepfake prevention. Nonces prevent request reuse; they do not prove that the image was physically captured now. No production payroll effect, geofence or trusted-camera attestation is claimed.

Deployment: no database migration. Back up the affected controller/routes/assets and config; ship code disabled until worker health, engine tests and admin live capture pass. Rollback by reverting release files and removing ATTENDANCE_FACE_URL/KEY; encrypted pilot references can be deleted via the protected UI.

Current presentation deployment: the shared host reaches the local CPU worker through an SSH reverse tunnel bound to remote 127.0.0.1:18012 and local 127.0.0.1:8012. No public model port is opened. Both worker and tunnel must remain running. This is intentionally a demo topology, not a production availability promise. Stop the recorded tunnel PID in tmp/attendance-face-tunnel.pid to revoke access, or disable ATTENDANCE_FACE_URL on the host. A persistent VPS/private compute service is needed before staff rollout.

Checks run: PHP feature tests (admin-only, encrypted reference, one-time nonce, spoof/mismatch/unavailable rejection); browser tests with simulated camera/engine (consent, success/failure, export, delete, mobile); real local SFace same-person and different-person comparisons on upstream public test fixtures; blank image and unauthenticated API rejection. Actual admin camera and representative spoof/appearance trials remain manual acceptance checks.
