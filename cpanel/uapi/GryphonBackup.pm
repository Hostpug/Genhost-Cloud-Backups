package Cpanel::API::GryphonBackup;

# Gryphon Backup: UAPI module (runs as the cPanel user).
# The page calls  execute/GryphonBackup/request  with action + payload (JSON).
# Everything privileged happens in the AdminBin, which knows who the caller is.

use strict;
use warnings;

our $VERSION = '1.8.11';

use Cpanel::AdminBin::Call ();
use Cpanel::JSON           ();

our %API = (
    request => { needs_feature => 'gryphon_backup' },
);

my %ACTIONS = map { $_ => 1 } qw(
  status dest_save dest_test dest_delete oauth_start oauth_poll job_save job_delete job_run
  backups_list restore_start backup_mark queue_cancel excludes_save sftp_keygen
  history_clear restore_dismiss dest_speedtest
);

sub request {
    my ( $args, $result ) = @_;

    my $action  = $args->get('action')  // '';
    my $payload = $args->get('payload') // '{}';

    if ( !$ACTIONS{$action} ) {
        $result->raw_error('Unknown action.');
        return 0;
    }
    if ( length($payload) > 60000 ) {
        $result->raw_error('The request is too large.');
        return 0;
    }
    my $decoded = eval { Cpanel::JSON::Load($payload) };
    if ( ref $decoded ne 'HASH' ) {
        $result->raw_error('Invalid request.');
        return 0;
    }

    my $res = eval {
        Cpanel::AdminBin::Call::call( 'Gryphon', 'Backup', 'REQUEST', Cpanel::JSON::Dump( { action => $action, payload => $decoded } ) );
    };
    if ( my $err = $@ ) {
        warn "GryphonBackup: AdminBin call failed: $err";
        $result->raw_error('The backup service is not available right now. Please try again in a few minutes.');
        return 0;
    }
    if ( ref $res ne 'HASH' || !$res->{ok} ) {
        my $msg = ( ref $res eq 'HASH' && defined $res->{error} ) ? $res->{error} : 'The request failed.';
        $result->raw_error($msg);
        return 0;
    }

    $result->data( $res->{data} );
    return 1;
}

1;
