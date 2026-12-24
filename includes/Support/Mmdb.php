<?php
/**
 * A small reader for MaxMind DB files (GeoLite2 / GeoIP2 / DB-IP "Country" databases).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one record from a .mmdb file without loading it into memory: walks the binary search
 * tree for the address, then decodes the record it points at. Follows the MaxMind DB format,
 * version 2 (https://maxmind.github.io/MaxMind-DB/). Only reads; never writes.
 */
final class Mmdb {

	private const META_MARKER = "\xAB\xCD\xEFMaxMind.com";

	/**
	 * Open file.
	 *
	 * @var resource
	 */
	private $fh;

	/**
	 * Nodes in the search tree.
	 *
	 * @var int
	 */
	private int $node_count;
	/**
	 * Bits per record (24, 28 or 32).
	 *
	 * @var int
	 */
	private int $record_size;
	/**
	 * 4 or 6.
	 *
	 * @var int
	 */
	private int $ip_version;
	/**
	 * Bytes in the search tree.
	 *
	 * @var int
	 */
	private int $tree_size;
	/**
	 * Where the data section starts.
	 *
	 * @var int
	 */
	private int $data_start;
	/**
	 * Node where IPv4 addresses start (-1: not looked up yet).
	 *
	 * @var int
	 */
	private int $ipv4_start = -1;

	/**
	 * Opens a database.
	 *
	 * @param string $path File.
	 * @throws \RuntimeException When the file isn't a MaxMind DB.
	 */
	public function __construct( string $path ) {
		$fh = is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- binary random access; WP_Filesystem can't seek.
		if ( ! $fh ) {
			throw new \RuntimeException( 'Can’t open the database.' );
		}
		$this->fh = $fh;
		$size     = (int) filesize( $path );
		$tail     = min( $size, 128 * 1024 );
		fseek( $fh, $size - $tail );
		$buf = (string) fread( $fh, $tail ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$at  = strrpos( $buf, self::META_MARKER );
		if ( false === $at ) {
			throw new \RuntimeException( 'Not a MaxMind DB file.' );
		}
		$meta_start = $size - $tail + $at + strlen( self::META_MARKER );
		$meta       = $this->decode( $meta_start, $meta_start )[0];
		if ( ! is_array( $meta ) || 2 !== (int) ( $meta['binary_format_major_version'] ?? 0 ) ) {
			throw new \RuntimeException( 'Unsupported MaxMind DB version.' );
		}
		$this->node_count  = (int) $meta['node_count'];
		$this->record_size = (int) $meta['record_size'];
		$this->ip_version  = (int) $meta['ip_version'];
		if ( ! in_array( $this->record_size, array( 24, 28, 32 ), true ) ) {
			throw new \RuntimeException( 'Unsupported record size.' );
		}
		$this->tree_size  = (int) ( $this->record_size * 2 / 8 * $this->node_count );
		$this->data_start = $this->tree_size + 16;
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		if ( is_resource( $this->fh ) ) {
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * The record for an address, or null when the database has none.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return mixed
	 */
	public function get( string $ip ) {
		$packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input just returns false.
		if ( false === $packed ) {
			return null;
		}
		$bits = strlen( $packed ) * 8;
		if ( 4 === $this->ip_version && 128 === $bits ) {
			return null; // An IPv6 address in an IPv4-only database.
		}
		$node = ( 32 === $bits && 6 === $this->ip_version ) ? $this->ipv4_start() : 0;
		for ( $i = 0; $i < $bits && $node < $this->node_count; $i++ ) {
			$bit  = 1 & ( ord( $packed[ $i >> 3 ] ) >> ( 7 - ( $i % 8 ) ) );
			$node = $this->record( $node, $bit );
		}
		if ( $node === $this->node_count || $node < $this->node_count ) {
			return null; // No data for this address.
		}
		$offset = $node - $this->node_count + $this->tree_size;
		return $this->decode( $offset, $this->data_start )[0];
	}

	/**
	 * Node where IPv4 addresses start in an IPv6 tree (after 96 zero bits).
	 */
	private function ipv4_start(): int {
		if ( $this->ipv4_start < 0 ) {
			$node = 0;
			for ( $i = 0; $i < 96 && $node < $this->node_count; $i++ ) {
				$node = $this->record( $node, 0 );
			}
			$this->ipv4_start = $node;
		}
		return $this->ipv4_start;
	}

	/**
	 * Reads one side of a tree node.
	 *
	 * @param int $node  Node number.
	 * @param int $right 0 for left, 1 for right.
	 */
	private function record( int $node, int $right ): int {
		$bytes = $this->record_size * 2 / 8;
		$b     = $this->read( $node * (int) $bytes, (int) $bytes );
		switch ( $this->record_size ) {
			case 24:
				$s = $right ? substr( $b, 3, 3 ) : substr( $b, 0, 3 );
				return (int) unpack( 'N', "\0" . $s )[1];
			case 28:
				if ( $right ) {
					return ( ( ord( $b[3] ) & 0x0F ) << 24 ) | ( ord( $b[4] ) << 16 ) | ( ord( $b[5] ) << 8 ) | ord( $b[6] );
				}
				return ( ( ord( $b[3] ) & 0xF0 ) << 20 ) | ( ord( $b[0] ) << 16 ) | ( ord( $b[1] ) << 8 ) | ord( $b[2] );
			default:
				return (int) unpack( 'N', $right ? substr( $b, 4, 4 ) : substr( $b, 0, 4 ) )[1];
		}
	}

	/**
	 * Reads bytes.
	 *
	 * @param int $offset From the start of the file.
	 * @param int $length Bytes.
	 * @throws \RuntimeException When the file is shorter than expected.
	 */
	private function read( int $offset, int $length ): string {
		if ( $length <= 0 ) {
			return '';
		}
		fseek( $this->fh, $offset );
		$s = (string) fread( $this->fh, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( strlen( $s ) !== $length ) {
			throw new \RuntimeException( 'The database is damaged.' );
		}
		return $s;
	}

	/**
	 * Decodes the value at an offset.
	 *
	 * @param int $offset Absolute file offset.
	 * @param int $base   Where pointers count from (the data section, or the metadata).
	 * @param int $depth  Nesting guard.
	 * @return array{0: mixed, 1: int} Value and the offset after it.
	 * @throws \RuntimeException On bad data.
	 */
	private function decode( int $offset, int $base, int $depth = 0 ): array {
		if ( $depth > 32 ) {
			throw new \RuntimeException( 'The database is damaged.' );
		}
		$ctrl = ord( $this->read( $offset++, 1 ) );
		$type = $ctrl >> 5;

		if ( 1 === $type ) { // Pointer.
			$ss  = ( $ctrl >> 3 ) & 0x3;
			$v   = $ctrl & 0x7;
			$buf = $this->read( $offset, $ss + 1 );
			if ( 0 === $ss ) {
				$ptr = ( $v << 8 ) | ord( $buf[0] );
			} elseif ( 1 === $ss ) {
				$ptr = ( ( $v << 16 ) | ( ord( $buf[0] ) << 8 ) | ord( $buf[1] ) ) + 2048;
			} elseif ( 2 === $ss ) {
				$ptr = ( ( $v << 24 ) | ( ord( $buf[0] ) << 16 ) | ( ord( $buf[1] ) << 8 ) | ord( $buf[2] ) ) + 526336;
			} else {
				$ptr = (int) unpack( 'N', $buf )[1];
			}
			return array( $this->decode( $base + $ptr, $base, $depth + 1 )[0], $offset + $ss + 1 );
		}
		if ( 0 === $type ) { // Extended type.
			$type = 7 + ord( $this->read( $offset++, 1 ) );
		}
		$size = $ctrl & 0x1F;
		if ( 29 === $size ) {
			$size = 29 + ord( $this->read( $offset, 1 ) );
			++$offset;
		} elseif ( 30 === $size ) {
			$size    = 285 + (int) unpack( 'n', $this->read( $offset, 2 ) )[1];
			$offset += 2;
		} elseif ( 31 === $size ) {
			$size    = 65821 + (int) unpack( 'N', "\0" . $this->read( $offset, 3 ) )[1];
			$offset += 3;
		}

		switch ( $type ) {
			case 2: // UTF-8 string.
			case 4: // Bytes.
				return array( $this->read( $offset, $size ), $offset + $size );
			case 3: // Double.
				return array( (float) unpack( 'E', $this->read( $offset, 8 ) )[1], $offset + 8 );
			case 15: // Float.
				return array( (float) unpack( 'G', $this->read( $offset, 4 ) )[1], $offset + 4 );
			case 5: // uint16.
			case 6: // uint32.
			case 8: // int32.
			case 9: // uint64.
			case 10: // uint128.
				$n = 0;
				foreach ( str_split( $this->read( $offset, $size ) ) as $byte ) {
					$n = $size > 7 ? $n * 256 + ord( $byte ) : ( $n << 8 ) | ord( $byte );
				}
				if ( 8 === $type && 4 === $size && $n >= 0x80000000 ) {
					$n -= 0x100000000;
				}
				return array( $size > 7 ? (string) $n : (int) $n, $offset + $size );
			case 7: // Map.
				$map = array();
				for ( $i = 0; $i < $size; $i++ ) {
					list( $k, $offset ) = $this->decode( $offset, $base, $depth + 1 );
					list( $v, $offset ) = $this->decode( $offset, $base, $depth + 1 );
					$map[ (string) $k ] = $v;
				}
				return array( $map, $offset );
			case 11: // Array.
				$list = array();
				for ( $i = 0; $i < $size; $i++ ) {
					list( $list[], $offset ) = $this->decode( $offset, $base, $depth + 1 );
				}
				return array( $list, $offset );
			case 14: // Boolean: the size is the value.
				return array( 0 !== $size, $offset );
			default: // 12 data cache container, 13 end marker: not used in records.
				throw new \RuntimeException( 'The database is damaged.' );
		}
	}
}
