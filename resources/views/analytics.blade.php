@extends('layouts.app')

@section('title', 'Askora Analytics')

@section('content')
<s-page heading="Analytics">
    <s-stack direction="inline" gap="base">
        <s-section heading="Widget Opens">
            <s-heading>{{ $totalOpens }}</s-heading>
        </s-section>
        <s-section heading="Questions Asked">
            <s-heading>{{ $totalQuestions }}</s-heading>
        </s-section>
    </s-stack>

    <s-section heading="Last 7 Days">
        @if ($last7Days->isEmpty())
            <s-paragraph>No activity yet in the last 7 days.</s-paragraph>
        @else
            <s-table>
                <s-table-header-row>
                    <s-table-header>Date</s-table-header>
                    <s-table-header>Event</s-table-header>
                    <s-table-header format="numeric">Count</s-table-header>
                </s-table-header-row>
                <s-table-body>
                    @foreach ($last7Days as $row)
                        <s-table-row>
                            <s-table-cell>{{ $row->day }}</s-table-cell>
                            <s-table-cell>{{ $row->type }}</s-table-cell>
                            <s-table-cell>{{ $row->total }}</s-table-cell>
                        </s-table-row>
                    @endforeach
                </s-table-body>
            </s-table>
        @endif
    </s-section>

    <s-section heading="Recent Questions">
        @if ($recentQuestions->isEmpty())
            <s-paragraph>No questions asked yet.</s-paragraph>
        @else
            <s-stack direction="block" gap="tight">
                @foreach ($recentQuestions as $q)
                    <s-paragraph>
                        {{ $q->question }}
                        <s-text color="subdued">({{ $q->created_at->diffForHumans() }})</s-text>
                    </s-paragraph>
                @endforeach
            </s-stack>
        @endif
    </s-section>
</s-page>
@endsection
