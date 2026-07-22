A customer on {{ $shop }} asked to speak with a human agent and nobody replied for {{ $waitedMinutes }} minute{{ $waitedMinutes === 1 ? '' : 's' }}.

Customer email: {{ $customerEmail ?? 'not provided' }}

{{ $customerEmail ? 'You can reply directly to this email to respond to the customer.' : '' }}
Full conversation:
{!! $transcript !!}
