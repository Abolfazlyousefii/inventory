import os
import unittest
from unittest.mock import Mock
os.environ.setdefault('ATTENDANCE_FACE_KEY','unit-test-private-key-at-least-32-characters')
import server
from fastapi import HTTPException
class FaceSafetyTest(unittest.TestCase):
 def tearDown(self): server.DeepFace=None
 def test_liveness_rejects_spoof_multiple_and_low_confidence(self):
  for faces in [[{'is_real':False,'antispoof_score':.99}],[{'is_real':True,'antispoof_score':.89}],[{'is_real':True,'antispoof_score':.99}]*2,[]]:
   server.DeepFace=Mock();server.DeepFace.extract_faces.return_value=faces
   with self.assertRaises(HTTPException):server.live_face(None)
 def test_liveness_requires_real_boolean_and_single_face(self):
  server.DeepFace=Mock();server.DeepFace.extract_faces.return_value=[{'is_real':True,'antispoof_score':.95}]
  server.live_face(None)
  self.assertTrue(server.DeepFace.extract_faces.call_args.kwargs['anti_spoofing'])
if __name__=='__main__':unittest.main()
