{{--
    A Product's photos. Each row gives the photo's name, size and state in
    words, and which is the main photo; its buttons name its file. A photo is
    drawn only when it is ready, with the Product's name as its alt text.

    Adding one is resources/console/photos.ts: the rows being sent, the reason
    field and the file field are its own (wire:ignore), and it announces each
    change politely in one status line.
--}}
@php($photos = $this->photos())
@php($canEditPhotos = $this->canEditPhotos())
<div
    class="console-photos"
    data-photos
    data-url="{{ $product === null ? '' : route('filament.console.products.photos', ['product' => $product->id]) }}"
    data-max-bytes="{{ \App\Modules\Catalogue\Actions\ProductImageAction::MAX_BYTES }}"
    data-too-big="{{ \App\Modules\Catalogue\Images\PhotoRefused::TOO_BIG }}"
    data-reason-needed="{{ \App\Modules\Catalogue\Actions\AddProductImage::REASON_NEEDED }}"
    data-not-arrived="{{ \App\Modules\Catalogue\Actions\CompleteProductImage::NOT_ARRIVED }}"
>
    <h3 id="product-photos-heading" class="console-panel-heading" tabindex="-1">Photos</h3>

    @if ($product === null)
        <p class="console-muted">Save the draft first. Its photos are added here once it is saved.</p>
    @else
        @if ($photos === [])
            <p class="console-muted">No photos yet.</p>
        @else
            <ul class="console-photo-list" aria-labelledby="product-photos-heading">
                @foreach ($photos as $photo)
                    <li class="console-photo" wire:key="photo-{{ $photo->id }}" data-photo-id="{{ $photo->id }}" data-photo-state="{{ $photo->status->value }}">
                        @if ($photo->isReady())
                            <img
                                class="console-photo-image"
                                src="{{ $this->mediaUrl($photo->media[320]) }}"
                                srcset="{{ $this->mediaUrl($photo->media[320]) }} 1x, {{ $this->mediaUrl($photo->media[640]) }} 2x"
                                alt="{{ $product->name }}"
                                loading="lazy"
                            >
                        @endif
                        <div class="console-photo-about">
                            <span class="console-photo-name">{{ $photo->fileName }}</span>
                            <span class="console-muted">{{ $photo->sizeWords() }}</span>
                            @if ($photo->isMain)
                                <strong data-main-photo>Main photo</strong>
                            @endif
                        </div>
                        <p class="console-photo-state" data-photo-words>{{ $photo->words() }}</p>
                        @if ($canEditPhotos)
                            <div class="console-row-actions">
                                @if ($photo->isReady() && ! $photo->isMain)
                                    <button type="button" class="console-button-secondary" wire:click="mountAction('makeMainPhoto', { photo: '{{ $photo->id }}' })">Make main<span class="sr-only"> {{ $photo->fileName }}</span></button>
                                @endif
                                <button type="button" class="console-button-secondary" wire:click="mountAction('removePhoto', { photo: '{{ $photo->id }}' })">Remove<span class="sr-only"> {{ $photo->fileName }}</span></button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($canEditPhotos)
            {{-- Only the reason is redrawn when the Product goes live: the rows being sent stay as they are. --}}
            <div wire:ignore wire:key="photo-reason-{{ $product->status }}">
                @if ($product->isActive())
                    <label class="console-label" for="product-photo-reason">Reason for adding photos <span class="console-field-need">needed</span></label>
                    <p id="product-photo-reason-hint" class="console-muted">Kept with the change, and shown in History to every staff member who opens this Product.</p>
                    <textarea id="product-photo-reason" class="console-input" rows="2" aria-describedby="product-photo-reason-hint product-photo-reason-error" data-photo-reason></textarea>
                    <p id="product-photo-reason-error" class="console-field-error" data-photo-error="reason" hidden></p>
                @endif
            </div>

            <div wire:ignore wire:key="photo-add" data-photo-add>
                <label class="console-label" for="product-photo-input">Add photos</label>
                <p id="product-photo-hint" class="console-muted">{{ $this->photoLimits() }}</p>
                <input
                    id="product-photo-input"
                    class="console-photo-input"
                    type="file"
                    multiple
                    accept="image/jpeg,image/png,image/webp,image/heic,image/heif,.jpg,.jpeg,.png,.webp,.heic,.heif"
                    aria-describedby="product-photo-hint product-photo-error"
                    data-photo-input
                >
                <p id="product-photo-error" class="console-field-error" data-photo-error="photo" hidden></p>
                <ul class="console-photo-list" aria-label="Photos being sent" data-photo-sending></ul>
                <p class="console-photo-status" role="status" aria-live="polite" data-photo-status></p>
            </div>
        @endif
    @endif
</div>
