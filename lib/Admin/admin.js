// 取り消せない操作は、実行前に確認する
document.addEventListener('submit', function (event) {
  var message = event.target.dataset.confirm;
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
});

// 値のコピー。HTTPS でも localhost でもない場合や、許可されていない場合は Clipboard API が使えないため、選択してコピーする
document.addEventListener('click', function (event) {
  var button = event.target.closest('[data-copy]');
  if (!button) {
    return;
  }
  var source = button.previousElementSibling;
  var done = function () {
    button.textContent = 'コピーしました';
    setTimeout(function () { button.textContent = 'コピー'; }, 1500);
  };
  var fallback = function () {
    window.getSelection().selectAllChildren(source);
    if (document.execCommand('copy')) {
      done();
    }
  };
  if (navigator.clipboard) {
    navigator.clipboard.writeText(source.textContent).then(done, fallback);
  } else {
    fallback();
  }
});
