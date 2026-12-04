var Module;
self.onmessage = ({data: code}) => {
    Module = {
        arguments: ['-d', 'auto_prepend_file=/app/vendor/autoload.php', '/playground.php'],
        preRun: [() => {
            ENV.USE_ZEND_ALLOC = '0';
            FS.writeFile('/playground.php', code);
        }],
        print: message => postMessage({message}),
        printErr: message => postMessage({message, diagnostic: true}),
        postRun: [() => postMessage({done: true})],
        onExit: code => postMessage({message: 'PHP exited with ' + code, done: true}),
        onAbort: reason => postMessage({message: String(reason), done: true})
    };
    importScripts('php.js');
};
