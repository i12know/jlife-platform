#!/bin/sh
# Makes the synthetic speech for the hosted QA demonstration (#391): John 1 in
# English and Vietnamese, saying only verse references. No Scripture text, no
# recording, no network. Never deployed. Needs espeak-ng, lame and php.
#   sh build.sh /output/folder
set -eu
out="$1"; work="$(mktemp -d)"
for lang in en vi; do
	for v in $(seq 0 51); do
		case "$lang$v" in
			en0) text='Synthetic test audio. Not a Bible recording. John 1.' ;;
			vi0) text='Âm thanh thử nghiệm. Không phải bản đọc Kinh Thánh. Giăng 1.' ;;
			en*) text="Test audio. John 1, verse $v." ;;
			vi*) text="Âm thanh thử nghiệm. Giăng 1, câu $v." ;;
		esac
		voice="$lang"; [ "$lang" = vi ] || voice=en-us
		espeak-ng -v "$voice" -s 150 -w "$work/$lang-$v.wav" "$text"
	done
done
# Join the clips with 0.6 s of silence; a verse starts 0.3 s before its voice.
php -r '
	[ , $work, $out ] = $argv;
	$rate = 22050; $gap = str_repeat( "\0", (int) ( 0.6 * $rate ) * 2 ); $times = array();
	foreach ( array( "en", "vi" ) as $lang ) {
		$pcm = "";
		for ( $v = 0; $v <= 51; $v++ ) {
			if ( $v ) { $times["$lang-JHN-1"][ $v ] = round( strlen( $pcm ) / 2 / $rate - 0.3, 2 ); }
			$wav = file_get_contents( "$work/$lang-$v.wav" );
			if ( unpack( "v", $wav, 22 )[1] !== 1 || unpack( "V", $wav, 24 )[1] !== $rate || substr( $wav, 36, 4 ) !== "data" ) { exit( 1 ); }
			$pcm .= substr( $wav, 44, intdiv( strlen( $wav ) - 44, 2 ) * 2 ) . $gap;
		}
		$n = strlen( $pcm );
		file_put_contents( "$work/$lang.wav", "RIFF" . pack( "V", 36 + $n ) . "WAVEfmt " . pack( "VvvVVvv", 16, 1, 1, $rate, $rate * 2, 2, 16 ) . "data" . pack( "V", $n ) . $pcm );
	}
	file_put_contents( "$out/timings.json", json_encode( $times ) . "\n" );
' "$work" "$out"
for lang in en vi; do
	lame --quiet --cbr -b 24 -m m --tt 'Synthetic test audio. Not a Bible recording.' "$work/$lang.wav" "$out/$lang-JHN-1.mp3"
done
rm -r "$work"
