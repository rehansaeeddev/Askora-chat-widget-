@extends('layouts.app')

@section('title', 'Askora Dashboard')

@section('content')
@php
    $navQuery = 'shop=' . urlencode($shop) . ($host ? '&host=' . urlencode($host) : '');
    $statusLabel = ['handoff_requested' => 'Waiting', 'with_human' => 'With agent', 'closed' => 'Closed', 'ai' => 'AI'];
    $statusPillClass = [
        'handoff_requested' => 'askora-pill-warning',
        'with_human' => 'askora-pill-success',
        'closed' => 'askora-pill-accent',
        'ai' => 'askora-pill-accent',
    ];
@endphp

<s-page heading="Askora">
    <s-section heading="Widget status">
        @if ($settings->enabled)
            <s-banner tone="success">Your chat widget is enabled and live on your storefront.</s-banner>
        @else
            <s-banner tone="warning">Your chat widget is currently disabled. Turn it on from Settings.</s-banner>
        @endif

        <s-paragraph>
            Product sync status: <strong>{{ ucfirst($settings->sync_status ?? 'idle') }}</strong>
            @if ($settings->last_synced_at)
                (last synced {{ $settings->last_synced_at->diffForHumans() }})
            @endif
        </s-paragraph>

        @if ($pendingConversations > 0)
            <s-banner tone="warning">
                {{ $pendingConversations }} conversation{{ $pendingConversations === 1 ? '' : 's' }} waiting on a human agent right now.
                <a href="/conversations?{{ $navQuery }}">Go to Conversations</a>
            </s-banner>
        @endif
    </s-section>

    <s-section heading="At a glance">
        <s-stack direction="inline" gap="base">
            <div class="askora-stat-tile">
                <div class="askora-stat-number">{{ $totalOpens }}</div>
                <div class="askora-stat-label">Widget Opens</div>
            </div>
            <div class="askora-stat-tile">
                <div class="askora-stat-number">{{ $totalQuestions }}</div>
                <div class="askora-stat-label">Questions Asked</div>
            </div>
            <div class="askora-stat-tile">
                <div class="askora-stat-number">{{ $leadsCaptured }}</div>
                <div class="askora-stat-label">Leads Captured</div>
                <div class="askora-stat-label" style="margin-top:2px;font-size:11px;">No sign-in required</div>
            </div>
            <div class="askora-stat-tile">
                <div class="askora-stat-number">{{ $totalProducts }}</div>
                <div class="askora-stat-label">Products Synced</div>
            </div>
            <div class="askora-stat-tile">
                <div class="askora-stat-number">{{ $settings->currency ?? 'USD' }}</div>
                <div class="askora-stat-label">Store Currency</div>
            </div>
        </s-stack>
    </s-section>

    <s-section heading="Store setup">
        <s-stack direction="block" gap="tight">
            <s-paragraph>
                <span class="askora-pill {{ $settings->support_email ? 'askora-pill-success' : 'askora-pill-warning' }}">
                    {{ $settings->support_email ? 'Configured' : 'Not set' }}
                </span>
                Support email {{ $settings->support_email ? '(' . $settings->support_email . ')' : '- unanswered handoffs won\'t reach you by email until this is set.' }}
            </s-paragraph>
            <s-paragraph>
                <span class="askora-pill {{ $settings->custom_instructions ? 'askora-pill-success' : 'askora-pill-accent' }}">
                    {{ $settings->custom_instructions ? 'Custom' : 'Default' }}
                </span>
                AI tone &amp; instructions
            </s-paragraph>
            @if ($businessHours)
                <s-paragraph>
                    <span class="askora-pill askora-pill-accent">Hours</span>
                    {{ $businessHours }}
                </s-paragraph>
            @endif
        </s-stack>
    </s-section>

    @if ($recentConversations->count())
        <s-section heading="Recent conversations">
            <s-table>
                <s-table-header-row>
                    <s-table-header>Status</s-table-header>
                    <s-table-header>Updated</s-table-header>
                </s-table-header-row>
                <s-table-body>
                    @foreach ($recentConversations as $conversation)
                        <s-table-row>
                            <s-table-cell>
                                <span class="askora-pill {{ $statusPillClass[$conversation->status] ?? 'askora-pill-accent' }}">
                                    {{ $statusLabel[$conversation->status] ?? $conversation->status }}
                                </span>
                            </s-table-cell>
                            <s-table-cell>{{ $conversation->updated_at->diffForHumans() }}</s-table-cell>
                        </s-table-row>
                    @endforeach
                </s-table-body>
            </s-table>
            <s-button href="/conversations?{{ $navQuery }}">View all Conversations</s-button>
        </s-section>
    @endif

    <s-section heading="Quick links">
        <s-stack direction="inline" gap="base">
            <s-button href="/settings?{{ $navQuery }}" variant="primary">Edit Settings</s-button>
            <s-button href="/conversations?{{ $navQuery }}">Conversations</s-button>
            <s-button href="/analytics?{{ $navQuery }}">View Full Analytics</s-button>
            <s-button href="/manual?{{ $navQuery }}">Read the Manual</s-button>
        </s-stack>
    </s-section>
</s-page>
@endsection
