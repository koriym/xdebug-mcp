# Run from the repository root: vhs docs/images/xrepl.tape
Output docs/images/xrepl.gif

Set Shell bash
Set FontSize 18
Set Width 1200
Set Height 720
Set Padding 20
Set Theme "Dracula"
Set TypingSpeed 50ms

Hide
Type `export PATH="$PWD/bin:$PATH" PS1='$ ' && clear`
Enter
Show

Type "xrepl --break=demo/buggy.php:34 -- php demo/buggy.php"
Sleep 500ms
Enter
Sleep 4s

Type "p $sum"
Enter
Sleep 2s

Type "p $numbers"
Enter
Sleep 2.5s

Type "p count($numbers)"
Enter
Sleep 2.5s

Type "r"
Enter
Sleep 4s
