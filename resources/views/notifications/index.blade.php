@extends('layouts.app')

@section('title', 'Notification Center')

@section('content')
    <div class="notification-center-page">
    <div class="page-heading">
        <div>
            <p class="eyebrow">UPDATES</p>
            <h1>Notification Center</h1>
            <p>Business alerts and updates for the modules you can access.</p>
        </div>
        <span class="status-badge {{ $unreadCount > 0 ? 'stock-low' : 'stock-ok' }}">{{ $unreadCount }} unread</span>
    </div>

    <section class="panel" aria-labelledby="notification-center-heading">
        <div class="panel-heading">
            <div>
                <span class="panel-kicker">RECENT UPDATES</span>
                <h2 id="notification-center-heading">Notifications</h2>
                <p>Open an item to view the related record or module.</p>
            </div>
        </div>

        <div class="notification-list">
            @forelse ($notifications as $notification)
                <article @class(['notification-item', 'is-unread' => $notification['read_at'] === null, 'notification-'.$notification['severity']])>
                    <span class="notification-item-icon" aria-hidden="true">
                        {{ match ($notification['severity']) { 'critical' => '!', 'warning' => '!', 'success' => '✓', default => 'i' } }}
                    </span>
                    <div class="notification-item-body">
                        @if ($notification['action_url'])
                            <a class="notification-item-title" href="{{ $notification['action_url'] }}">{{ $notification['title'] }}</a>
                        @else
                            <strong class="notification-item-title">{{ $notification['title'] }}</strong>
                        @endif
                        <p>{{ $notification['description'] }}</p>
                        <div class="notification-item-meta">
                            <span>{{ str($notification['module'])->replace('-', ' ')->title() }}</span>
                            <span>{{ $notification['created_at'] }}</span>
                        </div>
                    </div>
                    @if ($notification['resolved_at'])
                        <span class="status-badge stock-ok">Resolved</span>
                    @elseif ($notification['read_at'] === null)
                        <span class="notification-unread-dot" aria-label="Unread"></span>
                    @endif
                </article>
            @empty
                <p class="notification-empty">You’re all caught up. New updates will appear here.</p>
            @endforelse
        </div>
    </section>
    </div>
@endsection
