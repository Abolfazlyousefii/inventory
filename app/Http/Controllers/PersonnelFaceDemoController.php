<?php
namespace App\Http\Controllers;
use App\Services\Personnel\AttendanceFaceEngine;
use App\Support\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache,Crypt,Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class PersonnelFaceDemoController extends Controller {
 private function guard(Request $r):int {$u=$r->user();abort_unless($u&&$u->is_active&&$u->can_access_erp&&$u->isAdministrator(),403);return (int)$u->id;}
 private function path(int $id):string {return 'attendance-demo/'.$id.'/reference.enc';}
 private function key(int $id):string {return 'attendance-demo.entries.'.$id;}
 private function reference(int $id):?string {$disk=Storage::disk('local');$p=$this->path($id);if(!$disk->exists($p))return null;if($disk->lastModified($p)<now()->subDays(7)->timestamp){$disk->delete($p);Cache::forget($this->key($id));return null;}return Crypt::decryptString($disk->get($p));}
 public function state(Request $r){$id=$this->guard($r);return response()->json(['configured'=>(bool)(config('attendance_face.url')&&config('attendance_face.key')),'enrolled'=>$this->reference($id)!==null,'entries'=>Cache::get($this->key($id),[])])->header('Cache-Control','no-store, private');}
 public function challenge(Request $r){$id=$this->guard($r);$data=$r->validate(['purpose'=>'required|in:enroll,verify']);$nonce=Str::random(48);Cache::put('attendance-face.nonce.'.$nonce,['id'=>$id,'session'=>hash('sha256',$r->session()->token()),'purpose'=>$data['purpose']],now()->addSeconds(60));return response()->json(['nonce'=>$nonce])->header('Cache-Control','no-store, private');}
 private function image(Request $r,int $id,string $purpose):string {
  $data=$r->validate(['nonce'=>'required|string|size:48','image'=>'required|string|max:2800000']);
  $key='attendance-face.nonce.'.$data['nonce'];$lock=Cache::lock($key.'.lock',10);abort_unless($lock->get(),409,'درخواست در حال بررسی است.');try{$nonce=Cache::pull($key);}finally{$lock->release();}
  if(!$nonce||$nonce['id']!==$id||$nonce['purpose']!==$purpose||!hash_equals($nonce['session'],hash('sha256',$r->session()->token())))throw ValidationException::withMessages(['image'=>'درخواست منقضی یا تکراری است؛ دوباره تصویر بگیرید.']);
  if(!preg_match('~^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$~D',$data['image'],$m))throw ValidationException::withMessages(['image'=>'تصویر معتبر دوربین لازم است.']);
  $raw=base64_decode($m[2],true);$size=$raw!==false?@getimagesizefromstring($raw):false;
  if(!$size||strlen($raw)>2*1024*1024||$size[0]<160||$size[1]<160||$size[0]>1920||$size[1]>1920||!in_array($size['mime'],['image/jpeg','image/png']))throw ValidationException::withMessages(['image'=>'تصویر باید JPEG یا PNG، با اندازه مناسب و حداکثر دو مگابایت باشد.']);
  return $data['image'];
 }
 public function enroll(Request $r,AttendanceFaceEngine $engine){$id=$this->guard($r);$r->validate(['consent'=>'required|accepted']);$image=$this->image($r,$id,'enroll');$lock=Cache::lock('attendance-face.user.'.$id,120);abort_unless($lock->get(),409,'یک بررسی دیگر در حال انجام است.');try{abort_if($this->reference($id)!==null,409,'ابتدا مرجع آزمایشی قبلی را حذف کنید.');$d=$engine->request('inspect',$image);if(($d['live']??null)!==true||($d['faces']??null)!==1)throw ValidationException::withMessages(['image'=>'چهرهٔ زنده و یکتا تأیید نشد؛ مرجع ذخیره نشد.']);Storage::disk('local')->put($this->path($id),Crypt::encryptString($image));ActivityLogger::logForActor($id,'attendance_demo_reference_enrolled',$r->user(),'ثبت مرجع آزمایشی چهره برای حساب خود ادمین؛ اعتبار ۷ روز.',[]);return response()->json(['enrolled'=>true]);}finally{$lock->release();}}
 public function verify(Request $r,AttendanceFaceEngine $engine){$id=$this->guard($r);$r->validate(['latitude'=>'required|numeric|between:-90,90','longitude'=>'required|numeric|between:-180,180','accuracy'=>'required|numeric|between:0,10000']);$image=$this->image($r,$id,'verify');$lock=Cache::lock('attendance-face.user.'.$id,120);abort_unless($lock->get(),409,'یک بررسی دیگر در حال انجام است.');try{$ref=$this->reference($id);if(!$ref)throw ValidationException::withMessages(['image'=>'ابتدا مرجع چهرهٔ حساب خودتان را ثبت کنید.']);$d=$engine->request('verify',$image,$ref);if(($d['live']??null)!==true||($d['matched']??null)!==true||($d['faces']??null)!==1)throw ValidationException::withMessages(['image'=>'هویت یا زنده‌بودن تأیید نشد؛ تردد ثبت نشد.']);$rows=Cache::get($this->key($id),[]);$last=end($rows);if($last&&now()->diffInSeconds(\Carbon\Carbon::parse($last['time']),true)<10)abort(429,'برای ثبت بعدی چند ثانیه صبر کنید.');$direction=(!$last||$last['direction']==='out')?'in':'out';$row=['time'=>now()->toIso8601String(),'direction'=>$direction,'status'=>'تطبیق چهره و زنده‌سنجی پاس شد؛ فقط آزمایشی'];$rows[]=$row;Cache::put($this->key($id),array_slice($rows,-50),now()->addDay());ActivityLogger::logForActor($id,'attendance_demo_verified',$r->user(),'تطبیق چهره و زنده‌سنجی آزمایشی؛ بدون اثر کارکرد واقعی.',['direction'=>$direction]);return response()->json(['verified'=>true]+$row);}finally{$lock->release();}}
 public function forget(Request $r){$id=$this->guard($r);$lock=Cache::lock('attendance-face.user.'.$id,120);abort_unless($lock->get(),409);try{Storage::disk('local')->delete($this->path($id));Cache::forget($this->key($id));ActivityLogger::logForActor($id,'attendance_demo_reference_deleted',$r->user(),'حذف مرجع چهره و ترددهای آزمایشی حساب خود.',[]);return response()->json(['deleted'=>true]);}finally{$lock->release();}}
}
