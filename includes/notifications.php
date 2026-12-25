<?php
function markRead(int $uid,int $id): void
{
    if (!row('SELECT 1 FROM notifications WHERE notification_id=? AND user_id=?',[$id,$uid])) throw new DomainException('Notification unavailable.');
    rows('UPDATE notifications SET is_read=1 WHERE notification_id=? AND user_id=?',[$id,$uid]);
}
function notificationList(int $uid): void
{
    $alerts=rows('SELECT * FROM notifications WHERE user_id=? ORDER BY is_read,sent_at DESC,notification_id DESC LIMIT 100',[$uid]);
    $unread=(int)(row('SELECT COUNT(*) AS total FROM notifications WHERE user_id=? AND is_read=0',[$uid])['total']??0);
    echo '<section class="notification-centre">';
    heading('NOTIFICATIONS','Your updates','Keep track of your bookings, community games and refunds.');
    echo '<div class="notification-toolbar"><strong>'.($unread?e($unread).' unread':'You’re all caught up').'</strong><small>Newest unread first · MYT</small></div>';
    if (!$alerts) { emptyState('No notifications yet. Booking and game updates will appear here.'); linkTo('my-bookings','My bookings','btn btn-outline-secondary'); echo '</section>'; return; }
    echo '<div class="notification-feed">';
    foreach ($alerts as $n) {
        $read=(bool)$n['is_read'];
        echo '<article class="notification-row'.($read?'':' is-unread').'"><div class="notification-symbol" aria-hidden="true">'.icon($read?'bell':'bell-ring').'</div><div class="notification-copy"><div class="notification-meta"><span class="notification-state">'.($read?'Read':'Unread').'</span><span>'.e(when($n['sent_at'])).'</span></div><p>'.e($n['message']).'</p></div><div class="notification-actions">';
        if ($n['booking_id']) linkTo('booking','View booking #'.$n['booking_id'],'btn btn-outline-secondary',['id'=>$n['booking_id']]);
        if (!$read) { formOpen('read'); hidden('id',$n['notification_id']); cta('Mark as read','btn btn-ink'); echo '</form>'; }
        echo '</div></article>';
    }
    echo '</div></section>';
}
