@props(['align' => 'left', 'sort' => null])
<th scope="col" {{ $attributes->class(['text-right' => $align === 'right', 'text-center' => $align === 'center'])->merge(['aria-sort' => $sort]) }}>{{ $slot }}</th>
