<form method="post" action="{{ $decision['url'] }}" data-personnel-decision class="leave-quick-actions" @if(isset($notificationReadUrl)) data-notification-read-url="{{ $notificationReadUrl }}" @endif>
@csrf<input type="hidden" name="version" value="{{ $decision['version'] }}">
<div class="leave-quick-buttons"><button type="submit" name="action" value="approve" class="leave-approve">✓ تأیید این مرحله</button><button type="button" data-leave-reject class="leave-reject" aria-expanded="false">رد با توضیح</button></div>
<div data-leave-reason hidden><label>علت رد درخواست<textarea name="body" rows="2" maxlength="4000" placeholder="دلیل رد را بنویسید…"></textarea></label><button type="submit" name="action" value="reject" class="leave-reject">ثبت رد درخواست</button></div>
<div data-leave-feedback role="status" aria-live="polite"></div>
</form>
