<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Share a photo</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f8fafc; color: #111827; margin: 0; padding: 24px; }
        main { max-width: 520px; margin: 40px auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; padding: 28px; }
        h1 { font-size: 22px; margin: 0 0 8px; }
        p { color: #4b5563; line-height: 1.5; }
        label { display: block; font-weight: 600; margin: 16px 0 6px; }
        input[type=file], input[type=text], textarea { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #d1d5db; border-radius: 8px; }
        button { margin-top: 18px; background: #111827; color: #fff; border: 0; border-radius: 8px; padding: 12px 18px; font-size: 15px; cursor: pointer; }
        .error { color: #b91c1c; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 10px; }
        .fine { font-size: 13px; color: #6b7280; }
    </style>
</head>
<body>
    <main>
        <h1>{{ $photoRequest->location->name }}</h1>
        <p>{{ $photoRequest->request_text }}</p>

        @if ($errors->any())
            <div class="error">
                @foreach ($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="post" action="{{ route('photo.store', ['photo' => $photoRequest->uuid]) }}" enctype="multipart/form-data">
            @csrf
            <label for="photo">Photograph (JPEG, PNG or WebP, up to 8 MB)</label>
            <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" required>

            <label for="source_note">Who took this photograph?</label>
            <input type="text" id="source_note" name="source_note" maxlength="500" placeholder="e.g. team member, owner">

            <label><input type="checkbox" name="consent" value="1" required> I confirm I am authorised to share this image and consent to its use for this business.</label>

            <button type="submit">Upload photograph</button>
        </form>
        <p class="fine">This link works for one upload and expires on {{ $photoRequest->expires_at?->isoFormat('LLL') }}.</p>
    </main>
</body>
</html>
