"""Private CPU DeepFace worker. Bind only to loopback; never expose directly."""
import base64
import hmac
import os
import threading
from contextlib import asynccontextmanager

os.environ.setdefault('TF_USE_LEGACY_KERAS', '1')
os.environ.setdefault('TF_CPP_MIN_LOG_LEVEL', '2')
os.environ.setdefault('CUDA_VISIBLE_DEVICES', '-1')
import cv2
import numpy as np
from fastapi import FastAPI, Header, HTTPException, Request
from pydantic import BaseModel, Field

_key = os.environ.get('ATTENDANCE_FACE_KEY', '')
if len(_key) < 32:
    raise RuntimeError('A private ATTENDANCE_FACE_KEY of at least 32 characters is required')
_lock = threading.Lock()
DeepFace = None

@asynccontextmanager
async def lifespan(app):
    global DeepFace
    from deepface import DeepFace as engine
    DeepFace = engine
    # Download/build before accepting requests; no success until all models load.
    engine.build_model(model_name='SFace')
    engine.build_model(model_name='Fasnet', task='spoofing')
    yield

app = FastAPI(docs_url=None, redoc_url=None, openapi_url=None, lifespan=lifespan)

@app.middleware('http')
async def private_api(request: Request, call_next):
    from starlette.responses import JSONResponse
    if not hmac.compare_digest(request.headers.get('authorization', ''), 'Bearer ' + _key):
        return JSONResponse({'detail': 'unauthorized'}, status_code=401)
    if int(request.headers.get('content-length', '0')) > 6_000_000:
        return JSONResponse({'detail': 'payload too large'}, status_code=413)
    return await call_next(request)

class ImageRequest(BaseModel):
    image: str = Field(max_length=2_800_000)
    reference: str | None = Field(default=None, max_length=2_800_000)

def decode(value: str):
    try:
        prefix, encoded = value.split(',', 1)
        if prefix not in ('data:image/jpeg;base64', 'data:image/png;base64'):
            raise ValueError()
        raw = base64.b64decode(encoded, validate=True)
        if len(raw) > 2_097_152:
            raise ValueError()
        img = cv2.imdecode(np.frombuffer(raw, np.uint8), cv2.IMREAD_COLOR)
        if img is None or min(img.shape[:2]) < 160 or max(img.shape[:2]) > 1920:
            raise ValueError()
        return img
    except Exception:
        raise HTTPException(422, 'invalid image') from None

def live_face(img):
    try:
        faces = DeepFace.extract_faces(img_path=img, detector_backend='opencv', enforce_detection=True,
                                       align=True, anti_spoofing=True)
        if len(faces) != 1 or faces[0].get('is_real') is not True:
            raise ValueError()
        score = float(faces[0].get('antispoof_score', 0))
        if not np.isfinite(score) or score < 0.9:
            raise ValueError()
    except ValueError:
        raise HTTPException(422, 'single live face required') from None

@app.get('/health')
def health():
    return {'ready': DeepFace is not None, 'model': 'SFace', 'anti_spoofing': 'Fasnet', 'demo_only': True}

@app.post('/inspect')
def inspect(data: ImageRequest):
    if not _lock.acquire(blocking=False):
        raise HTTPException(503, 'busy')
    try:
        live_face(decode(data.image))
        return {'live': True, 'faces': 1}
    except HTTPException:
        raise
    except Exception:
        raise HTTPException(503, 'engine failed') from None
    finally:
        _lock.release()

@app.post('/verify')
def verify(data: ImageRequest):
    if not data.reference:
        raise HTTPException(422, 'reference required')
    if not _lock.acquire(blocking=False):
        raise HTTPException(503, 'busy')
    try:
        image, reference = decode(data.image), decode(data.reference)
        live_face(image)
        result = DeepFace.verify(img1_path=reference, img2_path=image, model_name='SFace',
                                 detector_backend='opencv', distance_metric='cosine',
                                 enforce_detection=True, align=True)
        return {'live': True, 'faces': 1, 'matched': bool(result['verified'])}
    except HTTPException:
        raise
    except ValueError:
        raise HTTPException(422, 'face not usable') from None
    except Exception:
        raise HTTPException(503, 'engine failed') from None
    finally:
        _lock.release()
