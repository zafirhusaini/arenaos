<?php
function markRead(int $uid,int $id): void
{
    if (!row('SELECT 1 FROM notifications WHERE notification_id=? AND user_id=?',[$id,$uid])) throw new DomainException('Notification unavailable.');
    rows('UPDATE notifications SET is_read=1 WHERE notification_id=? AND user_id=?',[$id,$uid]);
}
function notificationList(int $uid): void
{
    heading('NOTIFICATIONS','Your updates','Booking changes, game decisions and refund updates appear here. Unread messages come first. Times are in Malaysia time.');
    $alerts=rows('SELECT * FROM notifications WHERE user_id=? ORDER BY is_read,sent_at DESC,notification_id DESC LIMIT 100',[$uid]);
    if (!$alerts) { emptyState('You are all caught up.'); return; }
    echo '<div class="flow-list">';
    foreach ($alerts as $n) {
        echo '<article class="panel spread notification-card"><div><p><span class="tag">'.($n['is_read']?'Read':'Unread').'</span> · '.e(when($n['sent_at'])).'</p><p>'.e($n['message']).'</p>';
        if ($n['booking_id']) linkTo('booking','View booking #'.$n['booking_id'],'back-link',['id'=>$n['booking_id']]);
        echo '</div>';
        if (!$n['is_read']) { formOpen('read'); hidden('id',$n['notification_id']); cta('Mark as read','btn btn-outline-secondary'); echo '</form>'; }
        echo '</article>';
    }
    echo '</div>';
}
