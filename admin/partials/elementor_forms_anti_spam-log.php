<?php
/**
 * Provide a admin area view for the plugin
 */
$spamcounter = get_option( 'spamcounter' );
$errorlog = get_option( 'errorlog' ) ? get_option( 'errorlog' )  : "Empty";

if(isset($_GET['clear_log'])){
	$emptylog = '{ 
	"spammer":[
      {
          "Type":"",
          "value":"",
          "Ip":"",
          "Country":"",
          "User agent":"",
          "Date":"",
     },
  ]}';
  update_option( 'errorlog',$emptylog );
}
if(isset($_GET['clear_counter'])){
  update_option( 'spamcounter',0 );
}

?>
<div class="wrap">
      <div id="icon-themes" class="icon32"></div>  
      <h2>Spam log</h2>  
      <!--NEED THE settings_errors below so that the errors/success messages are shown after submission - wasn't working once we started using add_menu_page and stopped using add_options_page so needed this-->
      <?php settings_errors(); ?>  
  <div class="log-warp" style="padding: 20px 0;">
        <p>Every time we mange to block spam, a line with the inforomation added here</p>
    <div>
		<button class="button" onclick="deletespam()">Rest Spam log</button>
		<button class="button" onclick="deletecount()">Rest counting</button>
    </div>
			<?php
          if($spamcounter > 0){?>
          	<p>You blocked <?php echo $spamcounter; ?> spam so far =)</p>
          <?php } 
        
$array = json_decode($errorlog, TRUE);
if(is_array($array)){
	echo build_table($array);
}else{
  echo "Empty log";
}
?>
        
        </div> <!-- open in the php Class -->



	<div style="background: #e8e8e8; padding: 20px;  text-align: center;">
	<h3>Did you like the plugin?</h3>
	<p>I'm a developer, and I'm developing pure free plugins! <br>Why?
<br>because I love it!
</p>
	<p>I plan to develop this plugin more, But I would like to use your help.<br>
For every 10 donations, I will upload a newer version of this plugin!
</p>
	<a href="https://paypal.me/yonifre" target="_blank">Donate here 🙂</a>
<p>Do you Have an idea how to improve this pluing? 
Share with me by Email - <a href="mailto:yonifre@gmail.com" target="_blank">yonifre@gmail.com</a></p></div>
  
<script>
function deletespam() {
  if (confirm("Do you want to delete the Spam log?")) {
    const urlParams = new URLSearchParams(window.location.search);
    urlParams.set('clear_log', '1');
    window.location.search = urlParams;
  //  location.reload();

  }
}

function deletecount() {
  if (confirm("Do you want to delete Spam counter?")) {
   const urlParams = new URLSearchParams(window.location.search);
   urlParams.set('clear_counter', '1');
   window.location.search = urlParams;
    //location.reload();

  }
}
if (window.location.href.indexOf("clear_counter") != -1 || window.location.href.indexOf("clear_log") != -1) {
  window.location.replace(location.protocol + '//' + location.host + location.pathname + "?page=elementor_forms_anti_spam-log.php");
}




  
</script>


</div>