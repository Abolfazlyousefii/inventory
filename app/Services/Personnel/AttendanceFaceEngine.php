<?php
namespace App\Services\Personnel;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
class AttendanceFaceEngine {
 public function request(string $action,string $image,?string $reference=null):array {
  $url=rtrim((string)config('attendance_face.url'),'/');$key=(string)config('attendance_face.key');
  abort_if(!$url||!$key,503,'موتور تشخیص چهره هنوز متصل نیست؛ تردد تأیید نشد.');
  $scheme=parse_url($url,PHP_URL_SCHEME);$host=parse_url($url,PHP_URL_HOST);
  abort_unless($scheme==='https'||($scheme==='http'&&in_array($host,['127.0.0.1','localhost','::1'])),503,'نشانی موتور باید خصوصی یا HTTPS باشد.');
  try {$res=Http::withToken($key)->connectTimeout(3)->timeout((int)config('attendance_face.timeout',90))->post($url.'/'.$action,array_filter(['image'=>$image,'reference'=>$reference],fn($v)=>$v!==null));}
  catch(\Illuminate\Http\Client\ConnectionException $e){abort(503,'موتور چهره در دسترس نیست؛ ثبت انجام نشد.');}
  if($res->status()===422)throw ValidationException::withMessages(['image'=>'یک چهرهٔ زنده و واضح لازم است؛ با نور مناسب دوباره تلاش کنید.']);
  abort_unless($res->successful(),503,'موتور چهره پاسخ معتبر نداد؛ ثبت انجام نشد.');
  $data=$res->json();abort_unless(is_array($data),503,'پاسخ موتور نامعتبر است.');
  return $data;
 }
}
