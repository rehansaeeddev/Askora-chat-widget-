@extends('layouts.app')

@section('title', 'Askora Settings')

@section('content')
<style>
    .askora-field { display: block; margin-bottom: 12px; }
    .askora-field span { display: block; font-size: 13px; font-weight: 600; margin-bottom: 4px; }
    .askora-field input[type="text"],
    .askora-field select,
    .askora-field textarea {
        width: 100%;
        padding: 6px 8px;
        border: 1px solid #c9cccf;
        border-radius: 6px;
        font-size: 14px;
        font-family: inherit;
    }
    .askora-field textarea {
        resize: vertical;
        min-height: 80px;
    }
    .askora-field .askora-hint {
        display: block;
        font-size: 12px;
        font-weight: 400;
        color: #6b6b6b;
        margin-top: 4px;
    }
</style>

<s-page heading="Widget Settings">
    <form method="POST" action="/settings">
        @csrf
        <input type="hidden" name="shop" value="{{ $shop }}">
        <input type="hidden" name="host" value="{{ $host }}">

        <s-section heading="General">
            <label class="askora-field">
                <span>Welcome Message</span>
                <input type="text" name="welcome_message" value="{{ $settings->welcome_message }}">
            </label>

            <label class="askora-field">
                <span>Offline Message</span>
                <input type="text" name="offline_message" value="{{ $settings->offline_message }}">
            </label>

            <label class="askora-field">
                <input type="checkbox" name="enabled" value="1" {{ $settings->enabled ? 'checked' : '' }}>
                Enable Widget
            </label>

            <s-select name="position" label="Position">
                <s-option value="bottom-right" {{ $settings->position === 'bottom-right' ? 'selected' : '' }}>Bottom right</s-option>
                <s-option value="bottom-left" {{ $settings->position === 'bottom-left' ? 'selected' : '' }}>Bottom left</s-option>
            </s-select>

            <s-color-picker name="color" label="Widget Color" value="{{ $settings->color }}"></s-color-picker>

            <label class="askora-field">
                <span>Support Email</span>
                <input type="text" name="support_email" value="{{ $settings->support_email }}" placeholder="support@yourstore.com">
            </label>
        </s-section>

        <s-section heading="AI Behavior">
            <label class="askora-field">
                <span>Custom Instructions</span>
                <textarea name="custom_instructions" placeholder="e.g. Always mention our 30-day return policy. Speak in a warm, casual tone. Never compare us to competitors by name.">{{ $settings->custom_instructions }}</textarea>
                <span class="askora-hint">These are added to the AI's instructions for every reply - use them for your brand's tone or store-specific rules. They can't override core safety rules (e.g. never inventing prices or promises).</span>
            </label>
        </s-section>

        <s-section heading="Business Hours">
            <label class="askora-field">
                <span>Timezone</span>
                <input type="text" name="timezone" value="{{ $settings->timezone ?? 'UTC' }}" placeholder="e.g. Asia/Karachi, America/New_York">
            </label>

            @php
                $days = ['monday' => 'Monday', 'tuesday' => 'Tuesday', 'wednesday' => 'Wednesday', 'thursday' => 'Thursday', 'friday' => 'Friday', 'saturday' => 'Saturday', 'sunday' => 'Sunday'];
                $hours = $settings->business_hours ?? [];
            @endphp

            <s-table>
                <s-table-header-row>
                    <s-table-header>Day</s-table-header>
                    <s-table-header>Closed</s-table-header>
                    <s-table-header>Open</s-table-header>
                    <s-table-header>Close</s-table-header>
                </s-table-header-row>
                <s-table-body>
                    @foreach ($days as $key => $label)
                        @php $day = $hours[$key] ?? ['closed' => false, 'open' => '09:00', 'close' => '18:00']; @endphp
                        <s-table-row>
                            <s-table-cell>{{ $label }}</s-table-cell>
                            <s-table-cell>
                                <input type="checkbox" name="hours[{{ $key }}][closed]" value="1" {{ ($day['closed'] ?? false) ? 'checked' : '' }}>
                            </s-table-cell>
                            <s-table-cell>
                                <input type="time" name="hours[{{ $key }}][open]" value="{{ $day['open'] ?? '09:00' }}">
                            </s-table-cell>
                            <s-table-cell>
                                <input type="time" name="hours[{{ $key }}][close]" value="{{ $day['close'] ?? '18:00' }}">
                            </s-table-cell>
                        </s-table-row>
                    @endforeach
                </s-table-body>
            </s-table>
        </s-section>

        <s-stack direction="inline" inlineAlignment="end">
            <s-button type="submit" variant="primary">Save Settings</s-button>
        </s-stack>
    </form>

    <s-section heading="Store Sync">
        <s-stack direction="block" gap="base">
            <s-paragraph>Syncs your products and store policies so the chat widget can answer with up-to-date info.</s-paragraph>
            <s-paragraph id="sync-message"></s-paragraph>
            <s-button id="sync-btn">Sync Products &amp; Policies</s-button>
        </s-stack>
    </s-section>
</s-page>

<script>
    var shop = "{{ $shop }}";
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    var syncBtn = document.getElementById('sync-btn');
    var syncMessage = document.getElementById('sync-message');
    var pollTimer = null;

    function checkStatus() {
        fetch('/sync/status?shop=' + encodeURIComponent(shop))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.status === 'done') {
                    clearInterval(pollTimer);
                    syncBtn.disabled = false;
                    syncMessage.textContent = 'Your store is synchronized.';
                }
            });
    }

    syncBtn.addEventListener('click', function () {
        syncBtn.disabled = true;
        syncMessage.textContent = 'Your request is in process...';

        fetch('/sync', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify({ shop: shop })
        })
            .then(function () {
                pollTimer = setInterval(checkStatus, 2000);
            })
            .catch(function () {
                syncBtn.disabled = false;
                syncMessage.textContent = 'Something went wrong. Please try again.';
            });
    });
</script>
@endsection
