<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>iPerform — KingsChat notifications</title>
<script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#f5f0ff] min-h-screen flex items-center justify-center p-4">
<div class="bg-white rounded-2xl p-8 w-full max-w-md shadow-sm space-y-4">
  <h1 class="text-xl font-bold text-gray-900">KingsChat notifications</h1>
  <p class="text-sm text-gray-500">
    Staff, supervisors, and Staff Performance receive a KingsChat message when an appraisal is submitted, graded, or approved.
    iPerform looks up each person by their username, which must be their KingsChat handle, without the @.
    KingsChat only delivers the message after that person has signed in with KingsChat once. If they delete that chat, they have to sign in again.
  </p>
  <p class="text-sm {{ $linked ? 'text-emerald-600' : 'text-amber-600' }}">
    {{ $linked }} of {{ $people }} people can receive KingsChat messages.
  </p>

  @if(session('success'))
  <div class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-sm">{{ session('success') }}</div>
  @endif
  @if(session('error'))
  <div class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm">{{ session('error') }}</div>
  @endif

  <form method="POST" action="{{ route('hr.kingschat.test') }}">
    @csrf
    <button class="w-full bg-[#3C3489] text-white py-2.5 rounded-lg font-medium text-sm hover:bg-[#26215C]">
      Send a test to my KingsChat
    </button>
  </form>
  <p class="text-[11px] text-gray-400">The test looks up your iPerform username on KingsChat and sends the message to that account.</p>
  <a href="{{ route('hr.dashboard') }}" class="block text-center text-sm text-gray-400 hover:text-[#3C3489]">Back to dashboard</a>
</div>
</body>
</html>
