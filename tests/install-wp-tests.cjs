const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { spawn, execFileSync } = require('child_process');
const { once } = require('events');
const assert = require('node:assert/strict');
const { test } = require('node:test');

const bash = process.env.NOPTIN_TEST_BASH || (process.platform === 'win32' ? 'C:/Program Files/Git/bin/bash.exe' : 'bash');

/** Convert native Windows paths for Bash command arguments and environment variables. */
function bashPath(value) {
	return value.replace(/\\/g, '/').replace(/^([A-Za-z]):/, (_, drive) => '/' + drive.toLowerCase());
}

/** Run Bash without shell interpolation and collect failure diagnostics. */
function run(args, options = {}) {
	const child = spawn(bash, args, options);
	let output = '';
	child.stdout.on('data', data => { output += data; });
	child.stderr.on('data', data => { output += data; });
	return once(child, 'close').then(([code]) => ({ code, output }));
}

/** Install through real curl against a local archive server, with no database access. */
test('installer matches refs, retries HTTP failures, follows redirects, and repairs partial installs', { timeout: 60000 }, async t => {
	const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'noptin-installer-')));
	t.after(() => {
		assert.equal(path.dirname(root), fs.realpathSync(os.tmpdir()));
		fs.rmSync(root, { recursive: true, force: true });
	});
	const fixture = path.join(root, 'fixture');
	const develop = path.join(fixture, 'wordpress-develop-fixture');
	fs.mkdirSync(path.join(develop, 'tests/phpunit/includes'), { recursive: true });
	fs.mkdirSync(path.join(develop, 'tests/phpunit/data'), { recursive: true });
	fs.writeFileSync(path.join(develop, 'tests/phpunit/includes/bootstrap.php'), '<?php // fixture bootstrap');
	fs.writeFileSync(path.join(develop, 'tests/phpunit/data/fixture.txt'), 'fixture data');
	fs.writeFileSync(path.join(develop, 'wp-tests-config-sample.php'), [
		'<?php',
		"define( 'ABSPATH', dirname( __FILE__ ) . '/src/' );",
		"define( 'DB_NAME', 'youremptytestdbnamehere' );",
		"define( 'DB_USER', 'yourusernamehere' );",
		"define( 'DB_PASSWORD', 'yourpasswordhere' );",
		"define( 'DB_HOST', 'localhost' );",
		''
	].join('\n'));
	fs.mkdirSync(path.join(fixture, 'wordpress/wp-content'), { recursive: true });
	fs.writeFileSync(path.join(fixture, 'wordpress/wp-content/fixture.php'), '<?php');
	const testsArchive = path.join(root, 'develop.tar.gz');
	const coreArchive = path.join(root, 'core.tar.gz');
	execFileSync(bash, ['-c', 'tar -czf "$1" -C "$2" wordpress-develop-fixture', 'fixture', bashPath(testsArchive), bashPath(fixture)]);
	execFileSync(bash, ['-c', 'tar -czf "$1" -C "$2" wordpress', 'fixture', bashPath(coreArchive), bashPath(fixture)]);

	const requests = [];
	let archiveFailures = 1;
	let permanentFailure = false;
	/** Serve deterministic WordPress metadata and archives with injected network errors. */
	function respond(req, res) {
		requests.push(req.url);
		if (req.url.includes('api.wordpress.org')) {
			res.end(JSON.stringify({ offers: [{ version: '7.2' }, { version: '7.1.4' }] }));
		} else if (req.url.includes('codeload.github.com')) {
			if (permanentFailure) { res.writeHead(404); res.end('missing ref'); }
			else if (archiveFailures-- > 0) { res.writeHead(504); res.end('temporary gateway failure'); }
			else { res.end(fs.readFileSync(testsArchive)); }
		} else if (req.url.includes('wordpress.org/wordpress-')) {
			res.writeHead(302, { Location: '/core-redirect' }); res.end();
		} else if (req.url === '/core-redirect') {
			res.end(fs.readFileSync(coreArchive));
		} else if (req.url.includes('raw.githubusercontent.com')) {
			res.end('<?php // fixture database drop-in');
		} else { res.writeHead(404); res.end(); }
	}
	const server = http.createServer(respond);
	server.listen(0, '127.0.0.1');
	await once(server, 'listening');
	t.after(() => new Promise(resolve => server.close(resolve)));
	const origin = 'http://127.0.0.1:' + server.address().port;
	const tools = path.join(root, 'tools');
	fs.mkdirSync(tools);
	for (const command of ['svn', 'mysql', 'mysqladmin']) {
		fs.writeFileSync(path.join(tools, command), '#!/usr/bin/env bash\necho "Unexpected external tool in installer fixture" >&2\nexit 1\n', { mode: 0o755 });
	}
	const realCurl = execFileSync(bash, ['-c', 'command -v curl'], { encoding: 'utf8' }).trim();
	fs.writeFileSync(path.join(tools, 'curl'), [
		'#!/usr/bin/env bash',
		'args=()',
		'for arg in "$@"; do',
		'  case "$arg" in https://*) args+=("$INSTALLER_ORIGIN/$arg") ;; *) args+=("$arg") ;; esac',
		'done',
		'exec "$INSTALLER_REAL_CURL" "\${args[@]}"',
		''
	].join('\n'), { mode: 0o755 });
	const bashEnv = path.join(root, 'bash-env');
	fs.writeFileSync(bashEnv, 'export PATH="$INSTALLER_TOOLS:$PATH"\n');
	const installer = bashPath(path.resolve(__dirname, '../bin/install-wp-tests.sh'));
	/** Create one isolated installation destination, optionally reusing an existing core. */
	function environment(name, coreExists = false) {
		const folder = path.join(root, name);
		fs.mkdirSync(folder);
		if (coreExists) { fs.mkdirSync(path.join(folder, 'core')); }
		return {
			...process.env,
			PATH: tools + path.delimiter + process.env.PATH,
			TMPDIR: bashPath(folder),
			WP_TESTS_DIR: bashPath(path.join(folder, 'tests')),
			WP_CORE_DIR: bashPath(path.join(folder, 'core')),
			BASH_ENV: bashPath(bashEnv),
			INSTALLER_TOOLS: bashPath(tools),
			INSTALLER_ORIGIN: origin,
			INSTALLER_REAL_CURL: realCurl
		};
	}
	/** Run installation with database creation explicitly disabled. */
	function install(version, env) {
		return run([installer, 'fixture_db', 'fixture_user', '', '127.0.0.1', version, 'true'], { env, cwd: root });
	}

	// A config in the current working directory must not prevent destination setup.
	fs.writeFileSync(path.join(root, 'wp-tests-config.php'), 'unrelated local config');
	const latest = environment('latest');
	const first = await install('latest', latest);
	assert.equal(first.code, 0, first.output + JSON.stringify(requests));
	assert.ok(requests.some(url => url.endsWith('/refs/heads/7.2')));
	assert.ok(requests.some(url => url.includes('wordpress.org/wordpress-7.2.tar.gz')));
	assert.ok(requests.includes('/core-redirect'));
	assert.equal(requests.filter(url => url.includes('codeload.github.com')).length, 2);
	const config = path.join(root, 'latest/tests/wp-tests-config.php');
	assert.match(fs.readFileSync(config, 'utf8'), /fixture_db/);
	assert.match(fs.readFileSync(config, 'utf8'), /fixture_user/);
	assert.ok(fs.existsSync(path.join(root, 'latest/tests/data/fixture.txt')));

	// Missing bootstrap files indicate an interrupted install; preserve existing config.
	fs.appendFileSync(config, '\n// preserved custom config\n');
	fs.unlinkSync(path.join(root, 'latest/tests/includes/bootstrap.php'));
	const repaired = await install('latest', latest);
	assert.equal(repaired.code, 0, repaired.output);
	assert.ok(fs.existsSync(path.join(root, 'latest/tests/includes/bootstrap.php')));
	assert.match(fs.readFileSync(config, 'utf8'), /preserved custom config/);

	for (const [version, ref] of [
		['6.4', 'refs/heads/6.4'],
		['6.4.0', 'refs/tags/6.4'],
		['6.4.3', 'refs/tags/6.4.3'],
		['7.2-RC1', 'refs/heads/7.2'],
		['nightly', 'refs/heads/trunk'],
		['trunk', 'refs/heads/trunk']
	]) {
		const before = requests.length;
		const result = await install(version, environment(version, true));
		assert.equal(result.code, 0, result.output);
		assert.ok(requests.slice(before).some(url => url.endsWith('/' + ref)), version);
	}

	permanentFailure = true;
	const rejected = await install('6.4', environment('permanent-failure', true));
	assert.notEqual(rejected.code, 0);
	assert.equal(fs.existsSync(path.join(root, 'permanent-failure/wordpress-develop.tar.gz')), false);
	assert.equal(fs.existsSync(path.join(root, 'permanent-failure/tests/includes/bootstrap.php')), false);
});
